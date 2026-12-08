<?php

namespace App\Services;

use App\Models\Account;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Issues credit notes against invoices.
 *
 * A credit note takes some quantity of an invoice's lines back, at the prices and tax
 * they were invoiced at. It lowers what the customer owes on that invoice, posts the
 * reversal of revenue, VAT and receivables (and of cost of sales for stocked products,
 * whose stock comes back), and can then be reported to ZRA as a refund receipt.
 *
 * It cannot exceed what is still owed on the invoice: money already received has to
 * be unallocated or refunded first, the same rule as voiding.
 */
class CreditNoteService
{
    public function __construct(private readonly StockService $stock) {}

    /**
     * @param  array{issue_date: string, reason_code: string, reason_note?: ?string, items: list<array{invoice_item_id: int, quantity: float|string}>}  $data
     */
    public function create(Invoice $invoice, array $data): CreditNote
    {
        abort_if(in_array($invoice->status, ['draft', 'void'], true), 422, 'Only issued invoices can be credited.');

        return DB::transaction(function () use ($invoice, $data) {
            // Lock the invoice so two credit notes cannot both take the same balance.
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $company = $invoice->company;

            $lines = $this->lines($invoice, $data['items'] ?? []);
            abort_if($lines === [], 422, 'Choose at least one line and quantity to credit.');

            $subtotal = round(array_sum(array_column($lines, 'subtotal')), 2);
            $tax      = round(array_sum(array_column($lines, 'tax_amount')), 2);
            $total    = round($subtotal + $tax, 2);

            abort_if(
                $total > round((float) $invoice->amount_due, 2) + 0.004,
                422,
                'A credit note cannot be more than is still owed on the invoice (ZMW '.number_format((float) $invoice->amount_due, 2)
                    .'). Unallocate or refund the payments received first.'
            );

            $note = $invoice->creditNotes()->create([
                'company_id'         => $company->id,
                'contact_id'         => $invoice->contact_id,
                'credit_note_number' => $company->nextCreditNoteNumber(),
                'issue_date'         => $data['issue_date'],
                'reason_code'        => $data['reason_code'],
                'reason_note'        => $data['reason_note'] ?? null,
                'subtotal'           => $subtotal,
                'tax_amount'         => $tax,
                'total'              => $total,
                'created_by'         => auth()->id(),
            ]);

            foreach ($lines as $i => $line) {
                $note->items()->create($line + ['sort_order' => $i]);
            }

            $this->post($note->load('items.product'), $invoice);

            $invoice->amount_credited = round((float) $invoice->amount_credited + $total, 2);
            $invoice->amount_due = max(0, round(
                (float) $invoice->total - (float) $invoice->amount_paid - (float) $invoice->amount_credited - (float) $invoice->withholding_tax_amount,
                2,
            ));
            if ($invoice->amount_due <= 0) {
                $invoice->status = 'paid';
            }
            $invoice->save();

            return $note;
        });
    }

    /**
     * The credit note's lines, priced as on the invoice. Crediting what is left of a
     * line takes exactly what is left of its amounts, so rounding never drifts.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(Invoice $invoice, array $requested): array
    {
        $items = $invoice->items()->get()->keyBy('id');

        $credited = DB::table('credit_note_items')
            ->join('credit_notes', 'credit_notes.id', '=', 'credit_note_items.credit_note_id')
            ->where('credit_notes.invoice_id', $invoice->id)
            ->groupBy('credit_note_items.invoice_item_id')
            ->selectRaw('credit_note_items.invoice_item_id, SUM(credit_note_items.quantity) as qty, SUM(credit_note_items.subtotal) as subtotal, SUM(credit_note_items.tax_amount) as tax')
            ->get()
            ->keyBy('invoice_item_id');

        $lines = [];

        foreach ($requested as $row) {
            $qty = round((float) ($row['quantity'] ?? 0), 3);
            if ($qty <= 0) {
                continue;
            }

            /** @var InvoiceItem|null $item */
            $item = $items->get((int) ($row['invoice_item_id'] ?? 0));
            abort_unless($item, 422, 'A credited line does not belong to this invoice.');

            $done       = $credited->get($item->id);
            $doneQty    = (float) ($done->qty ?? 0);
            $remaining  = round((float) $item->quantity - $doneQty, 3);

            abort_if(
                $qty > $remaining + 0.0005,
                422,
                "Only {$remaining} of \"{$item->description}\" is left to credit."
            );

            if (abs($qty - $remaining) < 0.0005) {
                $subtotal = round((float) $item->subtotal - (float) ($done->subtotal ?? 0), 2);
                $tax      = round((float) $item->tax_amount - (float) ($done->tax ?? 0), 2);
            } else {
                $share    = $qty / (float) $item->quantity;
                $subtotal = round((float) $item->subtotal * $share, 2);
                $tax      = round((float) $item->tax_amount * $share, 2);
            }

            $lines[] = [
                'invoice_item_id'  => $item->id,
                'account_id'       => $item->account_id,
                'product_id'       => $item->product_id,
                'tax_rate_id'      => $item->tax_rate_id,
                'description'      => $item->description,
                'quantity'         => $qty,
                'unit_price'       => $item->unit_price,
                'discount_percent' => $item->discount_percent,
                'subtotal'         => $subtotal,
                'tax_amount'       => $tax,
                'total'            => round($subtotal + $tax, 2),
                'item_type'        => $item->item_type ?? 'service',
                'cls_code_id'      => $item->cls_code_id,
            ];
        }

        return $lines;
    }

    /**
     * The mirror of the invoice's entry for the credited part:
     * DR revenue, DR output VAT, CR receivables; for stocked products
     * the stock comes back (DR inventory, CR cost of sales) at the cost it left at.
     */
    private function post(CreditNote $note, Invoice $invoice): void
    {
        $company = $note->company;

        $entry = JournalEntry::create([
            'company_id'      => $company->id,
            'entry_number'    => $company->nextJournalEntryNumber(),
            'entry_date'      => $note->issue_date,
            'description'     => "Credit note {$note->credit_note_number} — Invoice {$invoice->invoice_number}",
            'status'          => 'posted',
            'source'          => 'credit_note',
            'sourceable_type' => CreditNote::class,
            'sourceable_id'   => $note->id,
            'created_by'      => auth()->id(),
            'posted_at'       => now(),
        ]);

        $lines = [];
        $line = function (?int $accountId, string $description, float $debit, float $credit, ?int $contactId) use (&$lines, $entry) {
            if (! $accountId || ($debit <= 0 && $credit <= 0)) {
                return;
            }
            $lines[] = [
                'journal_entry_id' => $entry->id,
                'account_id'       => $accountId,
                'description'      => $description,
                'debit'            => round($debit, 2),
                'credit'           => round($credit, 2),
                'contact_id'       => $contactId,
                'sort_order'       => count($lines),
                'created_at'       => now(),
                'updated_at'       => now(),
            ];
        };

        $label = "Credit note {$note->credit_note_number}";

        $defaultIncomeId = Account::where('company_id', $company->id)
            ->where('type', 'income')->orderBy('code')->value('id');

        $note->items
            ->groupBy(fn ($item) => $item->account_id ?? $defaultIncomeId)
            ->each(fn ($items, $accountId) => $line((int) $accountId ?: null, "Revenue — {$label}", (float) $items->sum('subtotal'), 0, $note->contact_id));

        if ((float) $note->tax_amount > 0) {
            $vatId = Account::where('company_id', $company->id)->where('code', '2100')->value('id');
            $line($vatId, "Output VAT — {$label}", (float) $note->tax_amount, 0, null);
        }

        $line($invoice->receivable_account_id, $label, 0, (float) $note->total, $note->contact_id);

        $this->returnStock($note, $invoice, $entry, $line);

        JournalLine::insert($lines);
    }

    private function returnStock(CreditNote $note, Invoice $invoice, JournalEntry $entry, \Closure $line): void
    {
        $company = $note->company;

        foreach ($note->items as $item) {
            $product = $item->product;
            if (! $product || ! $product->tracksStock()) {
                continue;
            }

            // Back in at the cost it went out at on this invoice.
            $issued = StockMovement::where('sourceable_type', Invoice::class)
                ->where('sourceable_id', $invoice->id)
                ->where('product_id', $product->id)
                ->where('type', 'sale')
                ->latest('id')
                ->first();
            $unitCost = $issued ? (float) $issued->unit_cost : (float) $product->average_cost;

            $movement = $this->stock->receiveStock($product, (float) $item->quantity, $unitCost, [
                'type'             => 'return',
                'source'           => $note,
                'journal_entry_id' => $entry->id,
                'date'             => $note->issue_date,
                'description'      => "Returned — Credit note {$note->credit_note_number}",
            ]);

            $cost = round(abs((float) $movement->total_cost), 2);
            $invAcc  = $product->inventory_account_id ?? Account::where('company_id', $company->id)->where('code', '1300')->value('id');
            $cogsAcc = $product->cogs_account_id ?? Account::where('company_id', $company->id)->where('code', '5000')->value('id');

            if ($cost > 0 && $invAcc && $cogsAcc) {
                $line($invAcc, "Inventory returned — Credit note {$note->credit_note_number}", $cost, 0, null);
                $line($cogsAcc, "COGS reversed — Credit note {$note->credit_note_number}", 0, $cost, null);
            }
        }
    }
}
