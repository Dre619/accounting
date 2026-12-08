<?php

namespace App\Http\Controllers;

use App\Jobs\SubmitZraCreditNoteJob;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Services\CreditNoteService;
use App\Services\DocumentPdfService;
use App\Services\Vsdc\ZraReceiptQr;
use App\Services\ZraVsdcService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CreditNoteController extends Controller
{
    public function __construct(private readonly CreditNoteService $service) {}

    /** Pick which lines of the invoice, and how much of each, to credit. */
    public function create(Request $request, Invoice $invoice): Response
    {
        $this->authoriseInvoice($request, $invoice);
        abort_if(in_array($invoice->status, ['draft', 'void'], true), 422, 'Only issued invoices can be credited.');

        $credited = DB::table('credit_note_items')
            ->join('credit_notes', 'credit_notes.id', '=', 'credit_note_items.credit_note_id')
            ->where('credit_notes.invoice_id', $invoice->id)
            ->groupBy('credit_note_items.invoice_item_id')
            ->selectRaw('credit_note_items.invoice_item_id, SUM(credit_note_items.quantity) as qty')
            ->pluck('qty', 'invoice_item_id');

        $invoice->load(['contact:id,name', 'items.taxRate:id,name,rate']);

        return Inertia::render('credit-notes/Create', [
            'invoice' => $invoice->only('id', 'invoice_number', 'total', 'amount_due', 'zra_rcpt_no', 'contact'),
            'items'   => $invoice->items->map(fn ($item) => [
                'id'          => $item->id,
                'description' => $item->description,
                'quantity'    => (float) $item->quantity,
                'remaining'   => round((float) $item->quantity - (float) ($credited[$item->id] ?? 0), 3),
                'unit_price'  => (float) $item->unit_price,
                'subtotal'    => (float) $item->subtotal,
                'tax_amount'  => (float) $item->tax_amount,
                'tax_rate'    => $item->taxRate?->name,
            ]),
            'reasons' => collect(CreditNote::reasons())->map(fn ($label, $code) => ['code' => (string) $code, 'label' => $label])->values(),
            'reasonsFromZra' => CreditNote::reasonsFromZra(),
        ]);
    }

    public function store(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authoriseInvoice($request, $invoice);

        $data = $request->validate([
            'issue_date'              => ['required', 'date'],
            'reason_code'             => ['required', Rule::in(array_map('strval', array_keys(CreditNote::reasons())))],
            'reason_note'             => ['nullable', 'string', 'max:200'],
            'items'                   => ['required', 'array', 'min:1'],
            'items.*.invoice_item_id' => ['required', 'integer'],
            'items.*.quantity'        => ['required', 'numeric', 'min:0'],
        ]);

        try {
            $note = $this->service->create($invoice, $data);
        } catch (HttpException $e) {
            // Business rules (quantity left, amount still owed) read best next to the lines.
            throw_unless($e->getStatusCode() === 422, $e);

            return back()->withErrors(['items' => $e->getMessage()]);
        }

        return redirect()->route('credit-notes.show', $note)
            ->with('success', "Credit note {$note->credit_note_number} issued against invoice {$invoice->invoice_number}.");
    }

    public function show(Request $request, CreditNote $creditNote): Response
    {
        $this->authorise($request, $creditNote);

        $creditNote->load(['contact', 'invoice:id,invoice_number,zra_rcpt_no,zra_submitted_at', 'items.taxRate', 'createdBy:id,name']);

        return Inertia::render('credit-notes/Show', [
            'creditNote' => $creditNote,
            'zraQueue'   => $creditNote->vsdcRequest?->toStatusArray(),
            'zraQr'      => app(ZraReceiptQr::class)->dataUri($creditNote),
            'zraEnabled' => $request->user()->currentCompany->isVsdcReady(),
        ]);
    }

    public function print(Request $request, CreditNote $creditNote, DocumentPdfService $pdf): \Symfony\Component\HttpFoundation\Response
    {
        $this->authorise($request, $creditNote);

        $creditNote->load(['contact', 'invoice', 'items.taxRate']);
        $company = $request->user()->currentCompany;

        return $pdf->streamInline(
            'credit-notes.print',
            [
                'note' => $creditNote, 'company' => $company, 'logoSrc' => $pdf->logoDataUri($company->logo_path),
                'qrSrc' => app(ZraReceiptQr::class)->dataUri($creditNote),
            ],
            "Credit-Note-{$creditNote->credit_note_number}.pdf",
        );
    }

    /**
     * Report the credit note to ZRA: queued as a job in direct mode,
     * handed to the company's bridge agent in bridge mode.
     */
    public function submitZra(Request $request, CreditNote $creditNote, ZraVsdcService $vsdc): RedirectResponse
    {
        $this->authorise($request, $creditNote);
        $company = $request->user()->currentCompany;

        abort_if((bool) $creditNote->zra_submitted_at, 422, 'This credit note has already been submitted to ZRA.');
        abort_unless((bool) $creditNote->invoice->zra_rcpt_no, 422, "Submit invoice {$creditNote->invoice->invoice_number} to ZRA first.");

        if (! $company->usesVsdcBridge()) {
            SubmitZraCreditNoteJob::dispatch($creditNote);

            return back()->with('success', "Credit note {$creditNote->credit_note_number} queued for ZRA submission.");
        }

        abort_if((bool) $creditNote->vsdcRequest?->isActive(), 422, 'This credit note is already waiting for the VSDC bridge.');

        try {
            $vsdc->submitCreditNote($creditNote->load(['company', 'contact', 'invoice', 'items.taxRate', 'items.goodsCode', 'items.serviceCode']));
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Credit note {$creditNote->credit_note_number} queued. The VSDC bridge will submit it to ZRA.");
    }

    private function authoriseInvoice(Request $request, Invoice $invoice): void
    {
        abort_unless($invoice->company_id === $request->user()->currentCompany->id, 403);
    }

    private function authorise(Request $request, CreditNote $creditNote): void
    {
        abort_unless($creditNote->company_id === $request->user()->currentCompany->id, 403);
    }
}
