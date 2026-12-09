<?php

namespace App\Http\Controllers;

use App\Mail\InvoiceEmail;
use App\Models\Company;
use App\Models\GoodsCode;
use App\Models\Invoice;
use App\Models\ServiceCode;
use App\Services\DocumentPdfService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\Vsdc\ZraReceiptQr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class InvoiceController extends Controller
{
    public function __construct(private readonly InvoiceService $service) {}

    public function index(Request $request): Response
    {
        $company = $request->user()->currentCompany;
        $status  = $request->query('status', 'all');
        $search  = $request->query('search', '');

        $invoices = $company->invoices()
            ->with('contact:id,name')
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($search, fn ($q) =>
                $q->where('invoice_number', 'like', "%{$search}%")
                  ->orWhereHas('contact', fn ($c) => $c->where('name', 'like', "%{$search}%")))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $counts = $company->invoices()
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        return Inertia::render('invoices/Index', [
            'invoices'      => $invoices,
            'currentStatus' => $status,
            'search'        => $search,
            'counts'        => $counts,
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('invoices/Form', $this->formData($request));
    }

    public function store(Request $request): RedirectResponse
    {
        $data    = $this->validated($request);
        $company = $request->user()->currentCompany;
        $invoice = $this->service->store($company, $data);

        if ($request->hasFile('zra_invoice')) {
            $invoice->update([
                'zra_invoice_path' => $request->file('zra_invoice')
                    ->store("zra-invoices/{$company->id}", 'public'),
            ]);
        }

        return redirect()->route('invoices.show', $invoice)
            ->with('success', "Invoice {$invoice->invoice_number} created.");
    }

    public function show(Request $request, Invoice $invoice): Response
    {
        $this->authorise($request, $invoice);

        $invoice->load([
            'contact',
            'items.taxRate',
            'items.account:id,name,code',
            'createdBy:id,name',
        ]);

        return Inertia::render('invoices/Show', [
            'invoice'  => $invoice,
            'company'  => $request->user()->currentCompany->only(
                'name', 'address', 'city', 'tpin', 'vat_number', 'email', 'phone',
                ...Company::PAYMENT_DETAIL_FIELDS,
            ),
            'zraQueue' => $invoice->vsdcRequest?->toStatusArray(),
            // Codes the lines of an issued invoice still need before it can go to ZRA.
            'zraCodes' => app(\App\Services\Vsdc\ZraLineCodes::class)->panel($invoice),
            // For Issue and record payment on a draft.
            'bankAccounts' => $invoice->status === 'draft'
                ? $request->user()->currentCompany->accounts()->bankAccounts()->active()->orderBy('code')->get(['id', 'code', 'name'])
                : [],
            'zraQr'    => app(ZraReceiptQr::class)->dataUri($invoice),
            'creditNotes' => $invoice->creditNotes()
                ->orderBy('id')
                ->get(['id', 'credit_note_number', 'issue_date', 'reason_code', 'total', 'zra_submitted_at']),
        ]);
    }

    public function edit(Request $request, Invoice $invoice): Response
    {
        $this->authorise($request, $invoice);
        abort_unless($invoice->status === 'draft', 422, 'Only draft invoices can be edited.');

        $invoice->load(['items.taxRate', 'items.account']);

        return Inertia::render('invoices/Form', array_merge(
            $this->formData($request),
            ['invoice' => $invoice]
        ));
    }

    public function update(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorise($request, $invoice);
        $data    = $this->validated($request);
        $invoice = $this->service->update($invoice, $data);

        if ($request->hasFile('zra_invoice')) {
            if ($invoice->zra_invoice_path) {
                Storage::disk('public')->delete($invoice->zra_invoice_path);
            }
            $invoice->update([
                'zra_invoice_path' => $request->file('zra_invoice')
                    ->store("zra-invoices/{$invoice->company_id}", 'public'),
            ]);
        }

        return redirect()->route('invoices.show', $invoice)
            ->with('success', 'Invoice updated.');
    }

    public function send(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorise($request, $invoice);
        if ($invoice->status === 'draft' && ($missing = app(\App\Services\Vsdc\ZraAutoSubmit::class)->missingCode($invoice))) {
            return back()->with('error', $missing);
        }
        $this->service->send($invoice);
        $zra = app(\App\Services\Vsdc\ZraAutoSubmit::class)->invoice($invoice->fresh());

        return back()->with(
            $zra && str_starts_with($zra, 'It was not') ? 'warning' : 'success',
            trim("Invoice {$invoice->invoice_number} marked as sent. {$zra}"),
        );
    }

    /**
     * Issue a draft invoice and record its payment in one step, so that the invoice
     * reaches ZRA (when sent automatically) with the payment method it was paid by,
     * not as a credit sale.
     */
    public function issueAndPay(Request $request, Invoice $invoice, PaymentService $payments): RedirectResponse
    {
        $this->authorise($request, $invoice);
        abort_unless($invoice->status === 'draft', 422, 'Only a draft invoice can be issued with its payment.');
        if ($missing = app(\App\Services\Vsdc\ZraAutoSubmit::class)->missingCode($invoice)) {
            return back()->with('error', $missing);
        }

        $company = $request->user()->currentCompany;
        $data = $request->validate([
            'amount'             => ['required', 'numeric', 'min:0.01', 'max:'.(float) $invoice->total],
            'method'             => ['required', 'in:cash,bank_transfer,cheque,airtel_money,mtn_money,zamtel_money,other'],
            'payment_date'       => ['required', 'date'],
            'deposit_account_id' => ['required', 'integer', \Illuminate\Validation\Rule::exists('accounts', 'id')->where('company_id', $company->id)->where('is_bank_account', true)],
            'reference'          => ['nullable', 'string', 'max:100'],
        ]);

        $payment = DB::transaction(function () use ($invoice, $company, $data, $payments) {
            $this->service->send($invoice);

            return $payments->record($company, [
                'type'               => 'receipt',
                'contact_id'         => $invoice->contact_id,
                'payment_date'       => $data['payment_date'],
                'amount'             => $data['amount'],
                'method'             => $data['method'],
                'reference'          => $data['reference'] ?? null,
                'deposit_account_id' => $data['deposit_account_id'],
                'notes'              => "Paid on issue of invoice {$invoice->invoice_number}",
                'allocations'        => [['type' => 'invoice', 'id' => $invoice->id, 'amount' => $data['amount']]],
            ]);
        });

        $zra = app(\App\Services\Vsdc\ZraAutoSubmit::class)->invoice($invoice->fresh());

        return back()->with(
            $zra && str_starts_with($zra, 'It was not') ? 'warning' : 'success',
            trim("Invoice {$invoice->invoice_number} issued and payment {$payment->payment_number} recorded. {$zra}"),
        );
    }

    public function void(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorise($request, $invoice);
        $this->service->void($invoice);

        return back()->with('success', "Invoice {$invoice->invoice_number} has been voided.");
    }

    public function email(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorise($request, $invoice);
        abort_unless($invoice->contact->email, 422, 'This contact has no email address.');

        $invoice->load(['contact', 'items.taxRate', 'items.account:id,name,code']);
        $company = $request->user()->currentCompany;

        Mail::to($invoice->contact->email)
            ->send(new InvoiceEmail($invoice, $company));

        return back()->with('success', "Invoice {$invoice->invoice_number} emailed to {$invoice->contact->email}.");
    }

    public function print(Request $request, Invoice $invoice, DocumentPdfService $pdf): \Symfony\Component\HttpFoundation\Response
    {
        $this->authorise($request, $invoice);

        $invoice->load(['contact', 'items.taxRate', 'items.account:id,name,code']);
        $company = $request->user()->currentCompany;
        $logoSrc = $pdf->logoDataUri($company->logo_path);

        return $pdf->streamInline(
            'invoices.print',
            compact('invoice', 'company', 'logoSrc') + ['qrSrc' => app(ZraReceiptQr::class)->dataUri($invoice)],
            "Invoice-{$invoice->invoice_number}.pdf",
        );
    }

    public function destroy(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorise($request, $invoice);
        abort_unless($invoice->status === 'draft', 422, 'Only draft invoices can be deleted.');

        $invoice->delete();

        return redirect()->route('invoices.index')
            ->with('success', 'Invoice deleted.');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function formData(Request $request): array
    {
        $company = $request->user()->currentCompany;

        return [
            'invoice'      => null,
            'contacts'     => $company->contacts()->customers()->active()
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'tpin']),
            'accounts'     => $company->accounts()->active()->ofType('income')
                ->orderBy('code')
                ->get(['id', 'code', 'name']),
            // Businesses on turnover tax are not VAT registered, so no VAT is offered.
            'taxRates'     => $company->isOnTurnoverTax()
                ? collect()
                : $company->taxRates()->active()->vat()
                    ->orderBy('name')
                    ->get(['id', 'name', 'code', 'rate']),
            'vsdcEnabled'  => $company->usesZraCodes(),
            'zraClassSearch' => $company->usesZraCodes() && \App\Models\ZraItemClass::query()->exists(),
            'goodsCodes'   => GoodsCode::orderBy('name')->get(['id', 'name', 'hs_code']),
            'serviceCodes' => ServiceCode::orderBy('name')->get(['id', 'name', 'hs_code']),
            'products'     => $company->products()->active()->orderBy('name')
                ->get(['id', 'sku', 'name', 'type', 'sales_price', 'sales_account_id',
                    'tax_rate_id', 'item_type', 'cls_code_id', 'quantity_on_hand']),
        ];
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'contact_id'      => ['required', 'integer'],
            'issue_date'      => ['required', 'date'],
            'due_date'        => ['required', 'date', 'after_or_equal:issue_date'],
            'reference'       => ['nullable', 'string', 'max:100'],
            'zra_purchase_code' => ['nullable', 'string', 'max:6'],
            'notes'           => ['nullable', 'string', 'max:2000'],
            'footer'          => ['nullable', 'string', 'max:500'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items'           => ['required', 'array', 'min:1'],
            'items.*.id'               => ['nullable', 'integer'],
            'items.*.description'      => ['required', 'string', 'max:255'],
            'items.*.account_id'       => ['nullable', 'integer'],
            'items.*.product_id'       => ['nullable', 'integer'],
            'items.*.tax_rate_id'      => ['nullable', 'integer'],
            'items.*.quantity'         => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_price'       => ['required', 'numeric', 'min:0'],
            'items.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.item_type'        => ['nullable', 'in:goods,service'],
            'items.*.cls_code_id'      => ['nullable', 'integer'],
            'zra_invoice'              => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
    }

    private function authorise(Request $request, Invoice $invoice): void
    {
        abort_unless($invoice->company_id === $request->user()->currentCompany->id, 403);
    }
}
