<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\VsdcRequest;
use App\Models\ZraCode;
use App\Models\ZraItem;
use App\Models\Product;
use App\Models\GoodsCode;
use App\Models\TaxRate;
use App\Models\ZraBranch;
use App\Models\ZraImportItem;
use App\Models\ZraPurchase;
use App\Models\ZraItemClass;
use App\Models\ZraReceivedStock;
use App\Models\ZraStockReport;
use App\Services\BillService;
use App\Services\Vsdc\VsdcBridgeQueue;
use App\Services\Vsdc\ZraCodeBook;
use App\Services\Vsdc\ZraItemRegistry;
use App\Services\Vsdc\ZraStockReporter;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Talks to a company's ZRA VSDC, in one of two ways:
 *  - direct: the server POSTs to the VSDC itself (VSDC reachable from the server);
 *  - bridge: the request is queued and the company's bridge agent, running next to the
 *    VSDC on the client's network, relays it and reports the raw answer back to
 *    handleBridgeResult().
 * Either way the VSDC's answer is applied by the same apply*() methods.
 */
class ZraVsdcService
{
    public const ENDPOINT_INITIALIZE = '/initializer/selectInitInfo';
    public const ENDPOINT_SALE = '/trnsSales/saveSales';
    public const ENDPOINT_PURCHASE = '/trnsPurchase/savePurchases';
    public const ENDPOINT_SAVE_ITEM = '/items/saveItems';
    public const ENDPOINT_CODES = '/code/selectCodes';
    public const ENDPOINT_ITEM_CLASSES = '/itemClass/selectItemsClass';
    public const ENDPOINT_STOCK_IO = '/stock/saveStockItems';
    public const ENDPOINT_STOCK_MASTER = '/stockMaster/saveStockMaster';
    public const ENDPOINT_CUSTOMER = '/customers/selectCustomer';
    public const ENDPOINT_BRANCHES = '/branches/selectBranches';
    public const ENDPOINT_ITEMS = '/items/selectItems';
    public const ENDPOINT_STOCK_MOVES = '/stock/selectStockItems';
    public const ENDPOINT_PURCHASE_SALES = '/trnsPurchase/selectTrnsPurchaseSales';
    public const ENDPOINT_IMPORTS = '/imports/selectImportItems';
    public const ENDPOINT_IMPORT_UPDATE = '/imports/updateImportItems';

    /** lastReqDt for a first fetch of a code list: everything. */
    private const SINCE_THE_BEGINNING = '20000101000000';

    /** Kinds whose resultCd 001 ("no search result") means "nothing changed since last time", not an error. */
    private const LOOKUP_KINDS = [
        VsdcRequest::KIND_CODES, VsdcRequest::KIND_ITEM_CLASSES, VsdcRequest::KIND_CUSTOMER,
        VsdcRequest::KIND_BRANCHES, VsdcRequest::KIND_ITEMS, VsdcRequest::KIND_STOCK_MOVES,
        VsdcRequest::KIND_PURCHASE_SALES, VsdcRequest::KIND_IMPORTS,
    ];

    public function __construct(
        private readonly VsdcBridgeQueue $bridge,
        private readonly ZraItemRegistry $items,
        private readonly ZraStockReporter $stock,
    ) {}

    /**
     * Initialize the VSDC device for a company and store the returned SDC ID + MRC number.
     *
     * @return array|null The raw `data` block from the VSDC, or null when queued for the bridge
     * @throws RuntimeException on HTTP failure, non-000 result code or incomplete setup
     */
    public function initialize(Company $company): ?array
    {
        if (! $company->tpin || ! $company->vsdc_bhf_id || ! $company->hasVsdcRoute()) {
            throw new RuntimeException($company->usesVsdcBridge()
                ? 'Add the company TPIN and branch ID, and issue a bridge agent token, before initializing the device.'
                : 'Add the company TPIN, VSDC URL and branch ID before initializing the device.');
        }

        $payload = [
            'tpin'     => $company->tpin,
            'bhfId'    => $company->vsdc_bhf_id,
            'dvcSrlNo' => $company->vsdc_dvc_srl_no ?? '',
        ];

        if ($company->usesVsdcBridge()) {
            $this->bridge->enqueue($company, VsdcRequest::KIND_INITIALIZE, self::ENDPOINT_INITIALIZE, $payload);

            return null;
        }

        return $this->applyInitialization($company, $this->post($company, self::ENDPOINT_INITIALIZE, $payload));
    }

    /**
     * Submit a sales invoice to ZRA via the VSDC and store the receipt data on the invoice.
     *
     * @return array|null The raw `data` block from the VSDC, or null when queued for the bridge
     * @throws RuntimeException on HTTP failure, non-000 result code or invalid invoice data
     */
    public function submitSale(Invoice $invoice): ?array
    {
        $company = $invoice->company;
        $testRun = $this->assertConfiguredOrTestRun($company);

        [$payload, $items] = $this->withPreviewNumbers($testRun, fn () => $this->buildSalePayload($invoice, $company));
        $this->registerItems($company, $items, $testRun);

        if ($company->usesVsdcBridge()) {
            $this->bridge->enqueue($company, VsdcRequest::KIND_SALE, self::ENDPOINT_SALE, $payload, $invoice, $testRun);

            return null;
        }

        return $this->applySale($invoice, $this->post($company, self::ENDPOINT_SALE, $payload));
    }

    /**
     * Report a credit note to ZRA as a refund receipt (rcptTyCd R) against its
     * invoice's ZRA receipt, and store the receipt data on the credit note.
     *
     * @return array|null The raw `data` block from the VSDC, or null when queued for the bridge
     * @throws RuntimeException on HTTP failure, non-000 result code, or when the invoice is not on ZRA yet
     */
    public function submitCreditNote(CreditNote $note): ?array
    {
        $company = $note->company;
        $this->assertConfigured($company);

        if (! $note->invoice?->zra_rcpt_no) {
            throw new RuntimeException("Invoice {$note->invoice?->invoice_number} has not been accepted by ZRA yet. Submit it first, then the credit note.");
        }

        [$payload, $items] = $this->buildCreditNotePayload($note, $company);
        $this->registerItems($company, $items);

        if ($company->usesVsdcBridge()) {
            $this->bridge->enqueue($company, VsdcRequest::KIND_CREDIT_NOTE, self::ENDPOINT_SALE, $payload, $note);

            return null;
        }

        return $this->applySale($note, $this->post($company, self::ENDPOINT_SALE, $payload));
    }

    /**
     * Submit a purchase (bill) to ZRA via the VSDC and store the confirmation number on the bill.
     *
     * @return array|null The raw `data` block from the VSDC, or null when queued for the bridge
     * @throws RuntimeException on HTTP failure, non-000 result code or invalid bill data
     */
    public function submitPurchase(Bill $bill): ?array
    {
        $company = $bill->company;
        $testRun = $this->assertConfiguredOrTestRun($company);

        [$payload, $items] = $this->withPreviewNumbers($testRun, fn () => $this->buildPurchasePayload($bill, $company));
        $this->registerItems($company, $items, $testRun);

        if ($company->usesVsdcBridge()) {
            $this->bridge->enqueue($company, VsdcRequest::KIND_PURCHASE, self::ENDPOINT_PURCHASE, $payload, $bill, $testRun);

            return null;
        }

        return $this->applyPurchase($bill, $this->post($company, self::ENDPOINT_PURCHASE, $payload));
    }

    /**
     * Register with ZRA (items/saveItems) the items of a document that ZRA does not
     * know yet, or that changed since, so the sale or purchase after it refers to
     * item codes ZRA accepts.
     *
     * Direct mode registers them now and stops at the first refusal, so the document
     * is not sent. Bridge mode queues them ahead of the document; the agent relays in
     * queue order, so they reach the VSDC first.
     *
     * @param  Collection<int, ZraItem>  $items
     * @throws RuntimeException when the VSDC refuses an item (direct mode)
     */
    public function registerItems(Company $company, Collection $items, bool $testRun = false): void
    {
        foreach ($items->unique('id')->whereNull('registered_at') as $item) {
            $payload = $this->buildItemPayload($item, $company);

            if (! $company->usesVsdcBridge()) {
                $this->applyItemRegistration($item, $this->post($company, self::ENDPOINT_SAVE_ITEM, $payload));

                continue;
            }

            try {
                $this->bridge->enqueue($company, VsdcRequest::KIND_ITEM, self::ENDPOINT_SAVE_ITEM, $payload, $item, $testRun);
            } catch (RuntimeException) {
                // Already being delivered to the VSDC for an earlier document: nothing to add.
            }
        }
    }

    /**
     * Fetch ZRA's standard codes and item classifications through the company's VSDC,
     * asking only for what changed since the company last fetched them.
     *
     * @return array{codes: int, item_classes: int}|null  how many entries were stored, or null when queued for the bridge
     * @throws RuntimeException on HTTP failure or an error from the VSDC (direct mode)
     */
    public function syncCodeLists(Company $company): ?array
    {
        $this->assertConfigured($company);
        // When the lists were last fetched decides what is asked for: read it as stored now.
        $company->refresh();

        $base = ['tpin' => $company->tpin, 'bhfId' => $company->vsdc_bhf_id];
        $codes = $base + ['lastReqDt' => $company->zra_codes_synced_at?->format('YmdHis') ?? self::SINCE_THE_BEGINNING];
        $classes = $base + ['lastReqDt' => $company->zra_item_classes_synced_at?->format('YmdHis') ?? self::SINCE_THE_BEGINNING];

        if ($company->usesVsdcBridge()) {
            $this->bridge->enqueue($company, VsdcRequest::KIND_CODES, self::ENDPOINT_CODES, $codes);
            $this->bridge->enqueue($company, VsdcRequest::KIND_ITEM_CLASSES, self::ENDPOINT_ITEM_CLASSES, $classes);

            return null;
        }

        return [
            'codes'        => $this->applyCodes($company, $this->post($company, self::ENDPOINT_CODES, $codes, lookup: true)),
            'item_classes' => $this->applyItemClasses($company, $this->post($company, self::ENDPOINT_ITEM_CLASSES, $classes, lookup: true)),
        ];
    }

    /**
     * Record what the bridge agent got back from the VSDC for a request.
     *
     * Transport problems (VSDC unreachable, timeouts, 5xx, 408/429) are retried with backoff;
     * a definite answer from the VSDC is final: resultCd 000 is applied to the document,
     * anything else fails the request so a person can fix the cause and resubmit.
     *
     * @param  string|null  $transportError  set when the agent got no HTTP answer at all
     */
    public function handleBridgeResult(VsdcRequest $request, ?int $httpStatus, ?string $body, ?string $transportError): void
    {
        if ($transportError !== null || $httpStatus === null) {
            $request->scheduleRetry('VSDC not reachable from the bridge: '.($transportError ?: 'no response'));

            return;
        }

        if ($httpStatus >= 500 || in_array($httpStatus, [408, 429], true)) {
            $request->scheduleRetry("VSDC answered HTTP {$httpStatus}: ".mb_substr((string) $body, 0, 500), $httpStatus);

            return;
        }

        $decoded = json_decode((string) $body, true);

        if ($httpStatus >= 300 || ! is_array($decoded)) {
            $request->markFailed("VSDC answered HTTP {$httpStatus}: ".mb_substr((string) $body, 0, 500), $httpStatus);

            return;
        }

        $resultCd = (string) ($decoded['resultCd'] ?? '');

        $lookup = in_array($request->kind, self::LOOKUP_KINDS, true);

        if ($resultCd !== '000' && ! ($lookup && $resultCd === '001')) {
            $request->markFailed(
                "VSDC returned error [{$resultCd}]: ".($decoded['resultMsg'] ?? 'Unknown error'),
                $httpStatus,
                $decoded,
            );

            return;
        }

        if ($request->kind !== VsdcRequest::KIND_INITIALIZE && ! $lookup && $request->document === null) {
            $request->markFailed('The VSDC accepted this request, but its document no longer exists to record the receipt on.', $httpStatus, $decoded);

            return;
        }

        DB::transaction(function () use ($request, $httpStatus, $decoded) {
            match ($request->kind) {
                VsdcRequest::KIND_INITIALIZE   => $this->applyInitialization($request->company, $decoded),
                VsdcRequest::KIND_SALE,
                VsdcRequest::KIND_CREDIT_NOTE  => $this->applySale($request->document, $decoded),
                VsdcRequest::KIND_PURCHASE     => $this->applyPurchase($request->document, $decoded),
                VsdcRequest::KIND_ITEM         => $this->applyItemRegistration($request->document, $decoded),
                VsdcRequest::KIND_CODES        => $this->applyCodes($request->company, $decoded),
                VsdcRequest::KIND_ITEM_CLASSES => $this->applyItemClasses($request->company, $decoded),
                VsdcRequest::KIND_STOCK_IO     => $this->applyStockReport($request->document, $decoded),
                VsdcRequest::KIND_STOCK_MASTER => null, // nothing to record: the quantity is ZRA's now
                VsdcRequest::KIND_CUSTOMER     => $this->applyCustomer($request->document, $decoded),
                VsdcRequest::KIND_BRANCHES     => $this->applyBranches($request->company, $decoded),
                VsdcRequest::KIND_ITEMS        => $this->applyRegisteredItems($request->company, $decoded),
                VsdcRequest::KIND_STOCK_MOVES  => $this->applyStockMoves($request->company, $decoded),
                VsdcRequest::KIND_PURCHASE_SALES => $this->applyPurchaseSales($request->company, $decoded),
                VsdcRequest::KIND_IMPORTS      => $this->applyImports($request->company, $decoded),
                VsdcRequest::KIND_PURCHASE_REJECT => $this->applyPurchaseReject($request->document, $decoded),
                VsdcRequest::KIND_IMPORT_UPDATE => $this->applyImportUpdate($request->document, $decoded),
            };

            $request->markSucceeded($httpStatus, $decoded);
        });
    }

    // ── Stock (VSDC API 3.8) ─────────────────────────────────────────────────

    /**
     * Report to ZRA the stock movements it has not been told about: one stock in/out
     * document per invoice, bill, credit note or adjustment (stock/saveStockItems), then
     * each product's quantity left (stockMaster/saveStockMaster). Items are registered first.
     *
     * Direct mode also resends documents an earlier run could not deliver; in bridge mode a
     * refused document stays in the failed list for Retry failed.
     *
     * @return int how many stock documents were sent or queued
     * @throws RuntimeException on HTTP failure or an error from the VSDC (direct mode)
     */
    public function reportStock(Company $company): int
    {
        $this->assertConfigured($company);
        $this->stock->prepare($company);

        $due = $company->zraStockReports()
            ->whereNull('reported_at')
            ->when($company->usesVsdcBridge(), fn ($q) => $q->whereNotIn('id', VsdcRequest::query()
                ->where('company_id', $company->id)
                ->where('document_type', (new ZraStockReport)->getMorphClass())
                ->select('document_id')))
            ->orderBy('sar_no')
            ->get();

        foreach ($due as $report) {
            $this->sendStockReport($company, $report);
        }

        if ($company->usesVsdcBridge()) {
            $this->resendStaleQuantities($company);
        }

        return $due->count();
    }

    /**
     * A quantity left could not be queued while the previous one for the product was being
     * delivered. Once ZRA has that one, send the quantity held now if it differs.
     */
    private function resendStaleQuantities(Company $company): void
    {
        $product = (new Product)->getMorphClass();
        $latest = VsdcRequest::query()
            ->where('company_id', $company->id)
            ->where('kind', VsdcRequest::KIND_STOCK_MASTER)
            ->where('document_type', $product)
            ->whereIn('id', VsdcRequest::query()
                ->where('company_id', $company->id)
                ->where('kind', VsdcRequest::KIND_STOCK_MASTER)
                ->where('document_type', $product)
                ->selectRaw('max(id)')
                ->groupBy('document_id'))
            ->where('status', VsdcRequest::STATUS_SUCCEEDED)
            ->get();

        $held = Product::whereIn('id', $latest->pluck('document_id'))->pluck('quantity_on_hand', 'id');

        foreach ($latest as $sent) {
            $now = (float) ($held[$sent->document_id] ?? $sent->payload['rsdQty']);
            if (abs($now - (float) $sent->payload['rsdQty']) > 0.00001) {
                $this->bridge->enqueue($company, VsdcRequest::KIND_STOCK_MASTER, self::ENDPOINT_STOCK_MASTER,
                    ['rsdQty' => $now] + $sent->payload, Product::find($sent->document_id));
            }
        }
    }

    private function sendStockReport(Company $company, ZraStockReport $report): void
    {
        [$payload, $zraItems, $masters] = $this->buildStockPayload($report, $company);

        // Every product on it has since lost its classification or been deleted: nothing to say.
        if ($payload['itemList'] === []) {
            $report->update(['reported_at' => now()]);

            return;
        }

        $this->registerItems($company, $zraItems);

        if ($company->usesVsdcBridge()) {
            $this->bridge->enqueue($company, VsdcRequest::KIND_STOCK_IO, self::ENDPOINT_STOCK_IO, $payload, $report);

            foreach ($masters as [$product, $master]) {
                try {
                    // A queued earlier quantity for the product is replaced by this newer one.
                    $this->bridge->enqueue($company, VsdcRequest::KIND_STOCK_MASTER, self::ENDPOINT_STOCK_MASTER, $master, $product);
                } catch (RuntimeException) {
                    // One is being delivered right now; the next report sends the newer quantity.
                }
            }

            return;
        }

        $this->applyStockReport($report, $this->post($company, self::ENDPOINT_STOCK_IO, $payload));

        foreach ($masters as [, $master]) {
            $this->post($company, self::ENDPOINT_STOCK_MASTER, $master);
        }
    }

    // ── Lookups (VSDC API 3.3, 3.4, 3.8) ─────────────────────────────────────

    /**
     * Check a contact's TPIN with ZRA (customers/selectCustomer): the taxpayer's name and
     * whether they are active, deregistered, or not known to ZRA.
     *
     * @return array<string, mixed>|null ZRA's record of the taxpayer (empty when unknown), or null when queued for the bridge
     * @throws RuntimeException when the contact has no TPIN, or on an error from the VSDC (direct mode)
     */
    public function checkTaxpayer(Contact $contact): ?array
    {
        $company = $contact->company;
        $this->assertConfigured($company);

        $tin = preg_replace('/\D/', '', (string) $contact->tpin);
        if ($tin === '') {
            throw new RuntimeException("{$contact->name} has no TPIN to check with ZRA.");
        }

        $payload = ['tpin' => $company->tpin, 'bhfId' => $company->vsdc_bhf_id, 'custmTin' => $tin];

        if ($company->usesVsdcBridge()) {
            $this->bridge->enqueue($company, VsdcRequest::KIND_CUSTOMER, self::ENDPOINT_CUSTOMER, $payload, $contact);

            return null;
        }

        return $this->applyCustomer($contact, $this->post($company, self::ENDPOINT_CUSTOMER, $payload, lookup: true));
    }

    /**
     * Fetch what ZRA holds for the branch: the company's branches, the items registered
     * for it, and stock movements other taxpayers reported to it. Only changes since the
     * last fetch are asked for.
     *
     * @return array{branches: int, items: int, stock_moves: int}|null  how many were stored, or null when queued for the bridge
     * @throws RuntimeException on an error from the VSDC (direct mode)
     */
    public function syncBranchData(Company $company): ?array
    {
        $this->assertConfigured($company);
        $company->refresh();

        $base = ['tpin' => $company->tpin, 'bhfId' => $company->vsdc_bhf_id];
        $since = fn ($at) => $base + ['lastReqDt' => $at?->format('YmdHis') ?? self::SINCE_THE_BEGINNING];

        $calls = [
            'branches'    => [VsdcRequest::KIND_BRANCHES, self::ENDPOINT_BRANCHES, $since($company->zra_branches_synced_at), 'applyBranches'],
            'items'       => [VsdcRequest::KIND_ITEMS, self::ENDPOINT_ITEMS, $since($company->zra_items_synced_at), 'applyRegisteredItems'],
            'stock_moves' => [VsdcRequest::KIND_STOCK_MOVES, self::ENDPOINT_STOCK_MOVES, $since($company->zra_stock_moves_synced_at), 'applyStockMoves'],
        ];

        if ($company->usesVsdcBridge()) {
            foreach ($calls as [$kind, $endpoint, $payload]) {
                $this->bridge->enqueue($company, $kind, $endpoint, $payload);
            }

            return null;
        }

        return array_map(
            fn (array $call) => $this->{$call[3]}($company, $this->post($company, $call[1], $call[2], lookup: true)),
            $calls,
        );
    }

    // ── Purchases and imports from ZRA (VSDC API 3.5, 3.7) ───────────────────

    /**
     * Fetch the sales other taxpayers reported with this company as the buyer, and the
     * goods customs cleared for it. Only changes since the last fetch are asked for.
     *
     * @return array{purchases: int, imports: int}|null how many were stored, or null when queued for the bridge
     * @throws RuntimeException on an error from the VSDC (direct mode)
     */
    public function syncIncoming(Company $company): ?array
    {
        $this->assertConfigured($company);
        $company->refresh();

        $base = ['tpin' => $company->tpin, 'bhfId' => $company->vsdc_bhf_id];
        $since = fn ($at) => $base + ['lastReqDt' => $at?->format('YmdHis') ?? self::SINCE_THE_BEGINNING];

        $calls = [
            'purchases' => [VsdcRequest::KIND_PURCHASE_SALES, self::ENDPOINT_PURCHASE_SALES, $since($company->zra_purchases_synced_at), 'applyPurchaseSales'],
            'imports'   => [VsdcRequest::KIND_IMPORTS, self::ENDPOINT_IMPORTS, $since($company->zra_imports_synced_at), 'applyImports'],
        ];

        if ($company->usesVsdcBridge()) {
            foreach ($calls as [$kind, $endpoint, $payload]) {
                $this->bridge->enqueue($company, $kind, $endpoint, $payload);
            }

            return null;
        }

        return array_map(
            fn (array $call) => $this->{$call[3]}($company, $this->post($company, $call[1], $call[2], lookup: true)),
            $calls,
        );
    }

    /**
     * A draft bill recording a purchase ZRA reported: the supplier (found by TPIN, or
     * added), its invoice number and lines. Submitting the bill to ZRA accepts the purchase.
     */
    public function billFromPurchase(ZraPurchase $purchase): Bill
    {
        abort_if($purchase->status !== ZraPurchase::PENDING || $purchase->bill_id, 422, 'This purchase has already been dealt with.');

        $company = $purchase->company;

        return DB::transaction(function () use ($purchase, $company) {
            $supplier = ($purchase->spplr_tin ? $company->contacts()->where('tpin', $purchase->spplr_tin)->first() : null)
                ?? $company->contacts()->create([
                    'name' => $purchase->spplr_nm ?: "Supplier {$purchase->spplr_tin}",
                    'type' => 'supplier',
                    'tpin' => $purchase->spplr_tin,
                ]);

            $rates = $company->taxRates()->active()->get();
            $expense = $company->accounts()->active()->ofType('expense')->orderBy('code')->value('id');

            $items = collect($purchase->items ?? [])->map(function (array $line) use ($rates, $expense) {
                $clsCd = preg_replace('/\D/', '', (string) ($line['itemClsCd'] ?? ''));
                $class = $clsCd !== '' ? ZraItemClass::where('item_cls_cd', $clsCd)->first() : null;
                $code = $clsCd !== '' ? GoodsCode::firstOrCreate(
                    ['hs_code' => (int) $clsCd],
                    ['name' => mb_substr($class?->item_cls_nm ?? (string) ($line['itemNm'] ?? $clsCd), 0, 255), 'description' => 'ZRA item classification'],
                ) : null;
                $taxCd = (string) ($line['taxTyCd'] ?? 'D');

                return [
                    'description' => mb_substr((string) ($line['itemNm'] ?? 'Item'), 0, 255),
                    'account_id'  => $expense,
                    'tax_rate_id' => $rates->first(fn (TaxRate $r) => $r->zraVatCategory() === $taxCd)?->id,
                    'quantity'    => (float) ($line['qty'] ?? 1) ?: 1,
                    'unit_price'  => (float) ($line['prc'] ?? 0),
                    'discount_percent' => (float) ($line['dcRt'] ?? 0),
                    'item_type'   => 'goods',
                    'cls_code_id' => $code?->id,
                ];
            })->all();

            $date = ($purchase->sales_dt ?? now())->toDateString();
            $bill = app(BillService::class)->store($company, [
                'contact_id'  => $supplier->id,
                'bill_number' => (string) $purchase->spplr_invc_no,
                'issue_date'  => $date,
                'due_date'    => $date,
                'notes'       => 'Recorded from the sale '.($purchase->spplr_nm ?: $purchase->spplr_tin).' reported to ZRA.',
                'items'       => $items,
            ]);

            $bill->update(['zra_purchase_id' => $purchase->id]);
            $purchase->update(['bill_id' => $bill->id]);

            return $bill->fresh();
        });
    }

    /**
     * Tell ZRA the company did not make this purchase (trnsPurchase/savePurchases, cancelled).
     *
     * @throws RuntimeException on an error from the VSDC (direct mode)
     */
    public function rejectPurchase(ZraPurchase $purchase, ?string $reason = null): ?array
    {
        abort_if($purchase->status !== ZraPurchase::PENDING, 422, 'This purchase has already been dealt with.');

        $company = $purchase->company;
        $this->assertConfigured($company);

        if ($reason !== null) {
            $purchase->update(['remark' => mb_substr($reason, 0, 400)]);
        }

        $payload = $this->buildPurchaseRejectPayload($purchase, $company);

        if ($company->usesVsdcBridge()) {
            $this->bridge->enqueue($company, VsdcRequest::KIND_PURCHASE_REJECT, self::ENDPOINT_PURCHASE, $payload, $purchase);

            return null;
        }

        return $this->applyPurchaseReject($purchase, $this->post($company, self::ENDPOINT_PURCHASE, $payload));
    }

    /**
     * Accept an imported item into a product, or reject it (imports/updateImportItems).
     * Accepting registers the product's item with ZRA first. The goods are then recorded
     * in the books as usual, with the bill for them.
     *
     * @throws RuntimeException when the product has no ZRA classification, or on an error from the VSDC (direct mode)
     */
    public function decideImport(ZraImportItem $import, bool $accept, ?Product $product = null, ?string $remark = null): ?array
    {
        abort_unless($import->isOpen(), 422, 'This import has already been dealt with.');

        $company = $import->company;
        $this->assertConfigured($company);

        $zraItem = null;
        if ($accept) {
            abort_unless($product && $product->company_id === $company->id, 422, 'Choose the product the imported goods are.');
            $product->loadMissing(['taxRate', 'goodsCode', 'serviceCode']);
            $clsCd = $product->itemClsCd();
            if (! $clsCd) {
                throw new RuntimeException("{$product->name} has no ZRA classification code. Give it one, then accept the import.");
            }
            $zraItem = $this->items->resolve($company, $product->id, (string) ($product->item_type ?: 'goods'), $product->name, $clsCd,
                $product->taxRate?->zraVatCategory() ?? 'D', (float) $product->sales_price);
            $this->registerItems($company, collect([$zraItem]));
        }

        $import->update(['product_id' => $accept ? $product->id : null, 'remark' => $remark !== null ? mb_substr($remark, 0, 400) : $import->remark]);

        $payload = [
            'tpin'           => $company->tpin,
            'bhfId'          => $company->vsdc_bhf_id,
            'taskCd'         => $import->task_cd,
            'dclDe'          => $import->dcl_de,
            'itemSeq'        => (int) $import->item_seq,
            'hsCd'           => $import->hs_cd,
            'itemClsCd'      => $zraItem?->item_cls_cd ?? mb_substr(preg_replace('/\D/', '', (string) $import->hs_cd), 0, 10),
            'itemCd'         => $zraItem?->item_cd,
            'imptItemSttsCd' => $accept ? ZraImportItem::APPROVED : ZraImportItem::CANCELLED,
            'remark'         => $import->remark,
            'modrNm'         => mb_substr($company->name, 0, 60),
            'modrId'         => 'admin',
        ];

        if ($company->usesVsdcBridge()) {
            $this->bridge->enqueue($company, VsdcRequest::KIND_IMPORT_UPDATE, self::ENDPOINT_IMPORT_UPDATE, $payload, $import);

            return null;
        }

        return $this->applyImportUpdate($import, $this->post($company, self::ENDPOINT_IMPORT_UPDATE, $payload));
    }

    // ── Applying VSDC answers (shared by direct and bridge modes) ────────────

    private function applyInitialization(Company $company, array $response): array
    {
        // The documented answer nests the device details in data.info; accept them flat too.
        $data = $response['data']['info'] ?? $response['data'] ?? [];

        $company->update([
            'vsdc_initialized' => true,
            'vsdc_sdc_id'      => $data['sdcId'] ?? null,
            'vsdc_mrc_no'      => $data['mrcNo'] ?? null,
            // Carry on from the last numbers the VSDC has seen, never going back.
            'vsdc_last_sale_invc_no' => max((int) $company->vsdc_last_sale_invc_no, (int) ($data['lastSaleInvcNo'] ?? 0)),
            'vsdc_last_pchs_invc_no' => max((int) $company->vsdc_last_pchs_invc_no, (int) ($data['lastPchsInvcNo'] ?? 0)),
        ]);

        return $data;
    }

    /** Store a sales receipt (invoice) or refund receipt (credit note) on its document. */
    private function applySale(Invoice|CreditNote $document, array $response): array
    {
        $data = $response['data'] ?? [];

        $document->update([
            'zra_submitted_at'  => now(),
            'zra_rcpt_no'       => $data['rcptNo']    ?? null,
            'zra_internal_data' => $data['intrlData'] ?? null,
            'zra_rcpt_sign'     => $data['rcptSign']  ?? null,
            'zra_sdc_id'        => $data['sdcId']     ?? null,
            'zra_mrc_no'        => $data['mrcNo']     ?? null,
            // Some VSDCs return the receipt's QR link; otherwise it is built for printing (ZraReceiptQr).
            'zra_qr_url'        => $data['qrCodeUrl'] ?? $data['qrUrl'] ?? null,
        ]);

        return $data;
    }

    private function applyPurchase(Bill $bill, array $response): array
    {
        $data = $response['data'] ?? [];

        $bill->update([
            'zra_submitted_at'    => now(),
            'zra_confirmation_no' => $data['rcptNo'] ?? ($data['confirmationNo'] ?? null),
        ]);
        $bill->zraPurchase?->update(['status' => ZraPurchase::ACCEPTED, 'decided_at' => now()]);

        return $data;
    }

    private function applyItemRegistration(ZraItem $item, array $response): array
    {
        $item->update(['registered_at' => now()]);

        return $response['data'] ?? [];
    }

    /**
     * Store the standard codes from a selectCodes answer: data.clsList[], each code
     * class with its codes in dtlList[]. Returns how many codes were stored.
     */
    private function applyCodes(Company $company, array $response): int
    {
        $rows = [];
        foreach ((array) ($response['data']['clsList'] ?? []) as $class) {
            foreach ((array) ($class['dtlList'] ?? []) as $code) {
                if (! isset($class['cdCls'], $code['cd'])) {
                    continue;
                }
                $rows[] = [
                    'cd_cls'       => (string) $class['cdCls'],
                    'cd_cls_nm'    => $class['cdClsNm'] ?? null,
                    'cd'           => (string) $code['cd'],
                    'cd_nm'        => (string) ($code['cdNm'] ?? $code['cd']),
                    'cd_desc'      => $code['cdDesc'] ?? null,
                    'user_dfn_cd1' => $code['userDfnCd1'] ?? null,
                    'srt_ord'      => isset($code['srtOrd']) ? (int) $code['srtOrd'] : null,
                    'use_yn'       => ($code['useYn'] ?? 'Y') === 'Y',
                    'created_at'   => now(),
                    'updated_at'   => now(),
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            ZraCode::upsert($chunk, ['cd_cls', 'cd'], ['cd_cls_nm', 'cd_nm', 'cd_desc', 'user_dfn_cd1', 'srt_ord', 'use_yn', 'updated_at']);
        }

        $company->update(['zra_codes_synced_at' => now()]);
        app(ZraCodeBook::class)->flush();

        return count($rows);
    }

    /**
     * Store the item classifications from a selectItemsClass answer: data.itemClsList[].
     * Returns how many were stored.
     */
    private function applyItemClasses(Company $company, array $response): int
    {
        $rows = [];
        foreach ((array) ($response['data']['itemClsList'] ?? []) as $class) {
            if (! isset($class['itemClsCd'])) {
                continue;
            }
            $rows[] = [
                'item_cls_cd'  => (string) $class['itemClsCd'],
                'item_cls_nm'  => (string) ($class['itemClsNm'] ?? $class['itemClsCd']),
                'item_cls_lvl' => isset($class['itemClsLvl']) ? (int) $class['itemClsLvl'] : null,
                'vat_cat_cd'   => $class['vatCatCd'] ?? $class['taxTyCd'] ?? null,
                'mjr_tg_yn'    => ($class['mjrTgYn'] ?? 'N') === 'Y',
                'use_yn'       => ($class['useYn'] ?? 'Y') === 'Y',
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            ZraItemClass::upsert($chunk, ['item_cls_cd'], ['item_cls_nm', 'item_cls_lvl', 'vat_cat_cd', 'mjr_tg_yn', 'use_yn', 'updated_at']);
        }

        $company->update(['zra_item_classes_synced_at' => now()]);

        return count($rows);
    }

    private function applyStockReport(ZraStockReport $report, array $response): array
    {
        $report->update(['reported_at' => now()]);

        return $response['data'] ?? [];
    }

    /** @return array<string, mixed> ZRA's record of the taxpayer, empty when ZRA does not know the TPIN */
    private function applyCustomer(?Contact $contact, array $response): array
    {
        $list = (array) ($response['data']['custList'] ?? []);
        $tin = $contact ? preg_replace('/\D/', '', (string) $contact->tpin) : null;
        $found = collect($list)->first(fn ($c) => (string) ($c['tpin'] ?? '') === $tin) ?? ($list[0] ?? []);

        $contact?->update([
            'zra_taxpayer_name'   => isset($found['taxprNm']) ? mb_substr((string) $found['taxprNm'], 0, 100) : null,
            'zra_taxpayer_status' => $found ? mb_substr((string) ($found['taxprSttsCd'] ?? 'A'), 0, 5) : 'NF',
            'zra_checked_at'      => now(),
        ]);

        return $found;
    }

    private function applyBranches(Company $company, array $response): int
    {
        $count = 0;
        foreach ((array) ($response['data']['bhfList'] ?? []) as $b) {
            if (! isset($b['bhfId'])) {
                continue;
            }
            $location = implode(', ', array_filter(array_map(
                fn ($k) => trim((string) ($b[$k] ?? '')),
                ['locDesc', 'sctrNm', 'dstrtNm', 'prvncNm'],
            )));

            ZraBranch::updateOrCreate(
                ['company_id' => $company->id, 'bhf_id' => (string) $b['bhfId']],
                [
                    'bhf_nm'      => isset($b['bhfNm']) ? mb_substr((string) $b['bhfNm'], 0, 60) : null,
                    'bhf_stts_cd' => $b['bhfSttsCd'] ?? null,
                    'hq'          => ($b['hqYn'] ?? 'N') === 'Y',
                    'location'    => $location !== '' ? mb_substr($location, 0, 400) : null,
                    'mgr_nm'      => isset($b['mgrNm']) ? mb_substr((string) $b['mgrNm'], 0, 60) : null,
                    'mgr_tel_no'  => isset($b['mgrTelNo']) ? mb_substr((string) $b['mgrTelNo'], 0, 20) : null,
                    'mgr_email'   => isset($b['mgrEmail']) ? mb_substr((string) $b['mgrEmail'], 0, 100) : null,
                ],
            );
            $count++;
        }

        $company->update(['zra_branches_synced_at' => now()]);

        return $count;
    }

    /** Mark the items ZRA lists for the branch as confirmed there. */
    private function applyRegisteredItems(Company $company, array $response): int
    {
        $codes = collect((array) ($response['data']['itemList'] ?? []))->pluck('itemCd')->filter()->map(fn ($c) => (string) $c)->unique();

        foreach ($codes->chunk(500) as $chunk) {
            ZraItem::where('company_id', $company->id)->whereIn('item_cd', $chunk->all())->update(['zra_confirmed_at' => now()]);
        }

        $company->update(['zra_items_synced_at' => now()]);

        return $codes->count();
    }

    private function applyStockMoves(Company $company, array $response): int
    {
        $count = 0;
        foreach ((array) ($response['data']['stockList'] ?? []) as $s) {
            if (! isset($s['sarNo'])) {
                continue;
            }
            ZraReceivedStock::updateOrCreate(
                [
                    'company_id'  => $company->id,
                    'cust_tpin'   => $s['custTpin'] ?? null,
                    'cust_bhf_id' => $s['custBhfId'] ?? null,
                    'sar_no'      => (int) $s['sarNo'],
                ],
                [
                    'ocrn_dt'       => isset($s['ocrnDt']) && preg_match('/^\d{8}$/', (string) $s['ocrnDt']) ? \Carbon\Carbon::createFromFormat('Ymd', (string) $s['ocrnDt'])->toDateString() : null,
                    'tot_item_cnt'  => (int) ($s['totItemCnt'] ?? count((array) ($s['itemList'] ?? []))),
                    'tot_taxbl_amt' => (float) ($s['totTaxblAmt'] ?? 0),
                    'tot_tax_amt'   => (float) ($s['totTaxAmt'] ?? 0),
                    'tot_amt'       => (float) ($s['totAmt'] ?? 0),
                    'remark'        => isset($s['remark']) ? mb_substr((string) $s['remark'], 0, 400) : null,
                    'items'         => array_values((array) ($s['itemList'] ?? [])),
                ],
            );
            $count++;
        }

        $company->update(['zra_stock_moves_synced_at' => now()]);

        return $count;
    }

    private function applyPurchaseSales(Company $company, array $response): int
    {
        $count = 0;
        foreach ((array) ($response['data']['saleList'] ?? []) as $s) {
            if (! isset($s['spplrInvcNo'])) {
                continue;
            }
            $keys = [
                'company_id'    => $company->id,
                'spplr_tin'     => isset($s['spplrTin']) ? (string) $s['spplrTin'] : null,
                'spplr_bhf_id'  => isset($s['spplrBhfId']) ? (string) $s['spplrBhfId'] : null,
                'spplr_invc_no' => (int) $s['spplrInvcNo'],
            ];
            $purchase = ZraPurchase::firstOrNew($keys);
            $purchase->fill([
                'spplr_nm'      => isset($s['spplrNm']) ? mb_substr((string) $s['spplrNm'], 0, 60) : null,
                'rcpt_ty_cd'    => $s['rcptTyCd'] ?? null,
                'pmt_ty_cd'     => $s['pmtTyCd'] ?? null,
                'sales_dt'      => isset($s['salesDt']) && preg_match('/^\d{8}$/', (string) $s['salesDt']) ? Carbon::createFromFormat('Ymd', (string) $s['salesDt'])->toDateString() : null,
                'cfm_dt'        => isset($s['cfmDt']) ? rescue(fn () => Carbon::parse((string) $s['cfmDt']), null, false) : null,
                'tot_taxbl_amt' => (float) ($s['totTaxblAmt'] ?? 0),
                'tot_tax_amt'   => (float) ($s['totTaxAmt'] ?? 0),
                'tot_amt'       => (float) ($s['totAmt'] ?? 0),
                'items'         => array_values((array) ($s['itemList'] ?? [])),
            ]);
            if (! $purchase->exists) {
                $purchase->remark = isset($s['remark']) ? mb_substr((string) $s['remark'], 0, 400) : null;
            }
            $purchase->save();
            $count++;
        }

        $company->update(['zra_purchases_synced_at' => now()]);

        return $count;
    }

    private function applyImports(Company $company, array $response): int
    {
        $count = 0;
        foreach ((array) ($response['data']['itemList'] ?? []) as $i) {
            if (! isset($i['taskCd'], $i['itemSeq'])) {
                continue;
            }
            $import = ZraImportItem::firstOrNew([
                'company_id' => $company->id,
                'task_cd'    => (string) $i['taskCd'],
                'dcl_de'     => isset($i['dclDe']) ? mb_substr((string) $i['dclDe'], 0, 8) : null,
                'item_seq'   => (int) $i['itemSeq'],
            ]);
            $import->fill([
                'dcl_no'          => isset($i['dclNo']) ? mb_substr((string) $i['dclNo'], 0, 50) : null,
                'hs_cd'           => isset($i['hsCd']) ? mb_substr((string) $i['hsCd'], 0, 17) : null,
                'item_nm'         => isset($i['itemNm']) ? mb_substr((string) $i['itemNm'], 0, 500) : null,
                'orgn_nat_cd'     => $i['orgnNatCd'] ?? null,
                'expt_nat_cd'     => $i['exptNatCd'] ?? null,
                'pkg'             => (float) ($i['pkg'] ?? 0),
                'pkg_unit_cd'     => $i['pkgUnitCd'] ?? null,
                'qty'             => (float) ($i['qty'] ?? 0),
                'qty_unit_cd'     => $i['qtyUnitCd'] ?? null,
                'tot_wt'          => isset($i['totWt']) ? (float) $i['totWt'] : null,
                'net_wt'          => isset($i['netWt']) ? (float) $i['netWt'] : null,
                'spplr_nm'        => isset($i['spplrNm']) ? mb_substr((string) $i['spplrNm'], 0, 500) : null,
                'agnt_nm'         => isset($i['agntNm']) ? mb_substr((string) $i['agntNm'], 0, 500) : null,
                'invc_fcur_amt'   => (float) ($i['invcFcurAmt'] ?? 0),
                'invc_fcur_cd'    => $i['invcFcurCd'] ?? null,
                'invc_fcur_excrt' => isset($i['invcFcurExcrt']) ? (float) $i['invcFcurExcrt'] : null,
            ]);
            // ZRA's status only counts until the company has answered (the sample spells it imptItemsttsCd).
            if (! $import->decided_at) {
                $import->status = (string) ($i['imptItemSttsCd'] ?? $i['imptItemsttsCd'] ?? $import->status ?? ZraImportItem::WAITING);
            }
            $import->save();
            $count++;
        }

        $company->update(['zra_imports_synced_at' => now()]);

        return $count;
    }

    private function applyPurchaseReject(ZraPurchase $purchase, array $response): array
    {
        $purchase->update(['status' => ZraPurchase::REJECTED, 'decided_at' => now()]);

        return $response['data'] ?? [];
    }

    private function applyImportUpdate(ZraImportItem $import, array $response): array
    {
        $import->update([
            'status'     => $import->product_id ? ZraImportItem::APPROVED : ZraImportItem::CANCELLED,
            'decided_at' => now(),
        ]);

        return $response['data'] ?? [];
    }

    // ── Payloads ──────────────────────────────────────────────────────────────

    /** savePurchases for a purchase ZRA reported that the company rejects: its own lines, cancelled. */
    private function buildPurchaseRejectPayload(ZraPurchase $purchase, Company $company): array
    {
        $buckets = array_fill_keys(['A', 'B', 'C1', 'C2', 'C3', 'D'], ['taxbl' => 0.0, 'tax' => 0.0]);
        $itemList = [];
        foreach (array_values($purchase->items ?? []) as $n => $line) {
            $cat = (string) ($line['taxTyCd'] ?? 'D');
            if (isset($buckets[$cat])) {
                $buckets[$cat]['taxbl'] += (float) ($line['taxblAmt'] ?? 0);
                $buckets[$cat]['tax'] += (float) ($line['taxAmt'] ?? 0);
            }
            $itemList[] = [
                'itemSeq'   => (int) ($line['itemSeq'] ?? $n + 1),
                'itemCd'    => $line['itemCd'] ?? null,
                'itemClsCd' => $line['itemClsCd'] ?? null,
                'itemNm'    => $line['itemNm'] ?? null,
                'bcd'       => $line['bcd'] ?? null,
                'pkgUnitCd' => $line['pkgUnitCd'] ?? null,
                'pkg'       => (float) ($line['pkg'] ?? 0),
                'qtyUnitCd' => $line['qtyUnitCd'] ?? null,
                'qty'       => (float) ($line['qty'] ?? 0),
                'prc'       => (float) ($line['prc'] ?? 0),
                'splyAmt'   => (float) ($line['splyAmt'] ?? 0),
                'dcRt'      => (float) ($line['dcRt'] ?? 0),
                'dcAmt'     => (float) ($line['dcAmt'] ?? 0),
                'taxblAmt'  => (float) ($line['taxblAmt'] ?? 0),
                'taxTyCd'   => $cat,
                'taxAmt'    => (float) ($line['taxAmt'] ?? 0),
                'totAmt'    => (float) ($line['totAmt'] ?? 0),
            ];
        }

        return [
            'tpin'        => $company->tpin,
            'bhfId'       => $company->vsdc_bhf_id,
            'invcNo'      => $this->invoiceNumber($purchase, $company, 'purchase'),
            'orgInvcNo'   => 0,
            'spplrTin'    => $purchase->spplr_tin,
            'spplrTpin'   => $purchase->spplr_tin,
            'spplrBhfId'  => $purchase->spplr_bhf_id,
            'spplrNm'     => $purchase->spplr_nm,
            'spplrInvcNo' => (int) $purchase->spplr_invc_no,
            'regTyCd'     => 'M',
            'pchsTyCd'    => 'N',
            'rcptTyCd'    => 'P',
            'pmtTyCd'     => $purchase->pmt_ty_cd ?? '01',
            'pchsSttsCd'  => '04',
            'cfmDt'       => now()->format('YmdHis'),
            'pchsDt'      => ($purchase->sales_dt ?? now())->format('Ymd'),
            'cnclReqDt'   => now()->format('YmdHis'),
            'cnclDt'      => now()->format('YmdHis'),
            'totItemCnt'  => count($itemList),
            ...$this->taxTotals($buckets),
            'totTaxblAmt' => (float) $purchase->tot_taxbl_amt,
            'totTaxAmt'   => (float) $purchase->tot_tax_amt,
            'totAmt'      => (float) $purchase->tot_amt,
            'remark'      => $purchase->remark,
            'regrId'      => 'admin',
            'regrNm'      => $company->name,
            'modrId'      => 'admin',
            'modrNm'      => $company->name,
            'itemList'    => $itemList,
        ];
    }


    /**
     * The saveStockItems body of a stock report, the ZRA items its lines refer to, and the
     * saveStockMaster body (quantity left now) for each product on it.
     *
     * @return array{0: array<string, mixed>, 1: Collection<int, ZraItem>, 2: list<array{0: Product, 1: array<string, mixed>}>}
     */
    private function buildStockPayload(ZraStockReport $report, Company $company): array
    {
        $itemList = [];
        $zraItems = collect();
        $masters = [];
        $totals = ['taxbl' => 0.0, 'tax' => 0.0];

        foreach ($this->stock->lines($report) as $line) {
            /** @var Product $product */
            $product = $line['product']->loadMissing(['taxRate', 'goodsCode', 'serviceCode']);
            $clsCd = $product->itemClsCd();
            if (! $clsCd) {
                continue;
            }

            $vatCat = $product->taxRate?->zraVatCategory() ?? 'D';
            $zraItem = $this->items->resolve($company, $product->id, (string) ($product->item_type ?: 'goods'), $product->name, $clsCd, $vatCat, (float) $product->sales_price);
            $zraItems->push($zraItem);

            $taxbl = round($line['qty'] * $line['price'], 2);
            $tax = in_array($vatCat, ['A', 'B'], true) ? round($taxbl * 0.16, 2) : 0.0;
            $totals['taxbl'] += $taxbl;
            $totals['tax'] += $tax;

            $itemList[] = [
                'itemSeq'    => count($itemList) + 1,
                'itemCd'     => $zraItem->item_cd,
                'itemClsCd'  => $clsCd,
                'itemNm'     => mb_substr($product->name, 0, 200),
                'bcd'        => null,
                'pkgUnitCd'  => $zraItem->pkg_unit_cd,
                'pkg'        => $line['qty'],
                'qtyUnitCd'  => $zraItem->qty_unit_cd,
                'qty'        => $line['qty'],
                'itemExprDt' => null,
                'prc'        => round($line['price'], 2),
                'splyAmt'    => $taxbl,
                'totDcAmt'   => 0,
                'taxblAmt'   => $taxbl,
                'taxTyCd'    => $vatCat,
                'taxAmt'     => $tax,
                'totAmt'     => round($taxbl + $tax, 2),
            ];

            $masters[$product->id] = [$product, [
                'tpin'    => $company->tpin,
                'bhfId'   => $company->vsdc_bhf_id,
                'itemCd'  => $zraItem->item_cd,
                'rsdQty'  => (float) $product->fresh()->quantity_on_hand,
                'regrId'  => 'admin',
                'regrNm'  => $company->name,
                'modrId'  => 'admin',
                'modrNm'  => $company->name,
            ]];
        }

        // The other party, when the stock moved to or from a customer or supplier.
        $contact = $report->sourceable?->contact ?? null;

        return [[
            'tpin'        => $company->tpin,
            'bhfId'       => $company->vsdc_bhf_id,
            'sarNo'       => $report->sar_no,
            'orgSarNo'    => $report->org_sar_no,
            'regTyCd'     => 'M',
            'custTpin'    => $contact?->tpin ?: null,
            'custNm'      => $contact ? mb_substr($contact->name, 0, 100) : null,
            'custBhfId'   => null,
            'sarTyCd'     => $report->sar_ty_cd,
            'ocrnDt'      => $report->ocrn_dt->format('Ymd'),
            'totItemCnt'  => count($itemList),
            'totTaxblAmt' => round($totals['taxbl'], 2),
            'totTaxAmt'   => round($totals['tax'], 2),
            'totAmt'      => round($totals['taxbl'] + $totals['tax'], 2),
            'remark'      => $report->remark,
            'regrId'      => 'admin',
            'regrNm'      => $company->name,
            'modrId'      => 'admin',
            'modrNm'      => $company->name,
            'itemList'    => $itemList,
        ], $zraItems, array_values($masters)];
    }


    private function buildItemPayload(ZraItem $item, Company $company): array
    {
        return [
            'tpin'          => $company->tpin,
            'bhfId'         => $company->vsdc_bhf_id,
            'itemCd'        => $item->item_cd,
            'itemClsCd'     => $item->item_cls_cd,
            'itemTyCd'      => $item->item_ty_cd,
            'itemNm'        => mb_substr($item->item_nm, 0, 200),
            'itemStdNm'     => null,
            'orgnNatCd'     => ZraItemRegistry::COUNTRY,
            'pkgUnitCd'     => $item->pkg_unit_cd,
            'qtyUnitCd'     => $item->qty_unit_cd,
            'vatCatCd'      => $item->vat_cat_cd,
            'iplCatCd'      => null,
            'tlCatCd'       => null,
            'exciseCatCd'   => null,
            'btchNo'        => null,
            'bcd'           => null,
            'dftPrc'        => (float) $item->dft_prc,
            'addInfo'       => null,
            'sftyQty'       => null,
            'isrcAplcbYn'   => 'N',
            'useYn'         => 'Y',
            'regrId'        => 'admin',
            'regrNm'        => $company->name,
            'modrId'        => 'admin',
            'modrNm'        => $company->name,
        ];
    }

    /** @return array{0: array<string, mixed>, 1: Collection<int, ZraItem>} the payload and the items it refers to */
    private function buildSalePayload(Invoice $invoice, Company $company): array
    {
        // ZRA receives each line's own amounts; a discount on the invoice as a whole is not
        // part of any line, so the receipt total would not match what the customer owes.
        if ((float) $invoice->discount_amount > 0) {
            throw new RuntimeException(
                "Invoice {$invoice->invoice_number} has a discount on the whole invoice, which ZRA cannot receive. Give the discount on the lines instead."
            );
        }

        return $this->salesPayload($company, $invoice->items->load(['taxRate', 'goodsCode', 'serviceCode']), [
            'orgInvcNo' => 0,
            'cisInvcNo' => $invoice->invoice_number,
            'rcptTyCd'  => 'S',
            'salesDt'   => $invoice->issue_date->format('Ymd'),
            'rfdRsnCd'  => null,
            'totAmt'    => (float) $invoice->total,
            'remark'    => $invoice->notes,
            'contact'   => $invoice->contact,
            'btmMsg'    => $invoice->footer ?? '',
            'pmtTyCd'   => $this->paymentType($invoice),
            'lpoNumber' => $invoice->reference,
            'prcOrdCd'  => $invoice->zra_purchase_code,
            'document'  => $invoice,
        ]);
    }

    /**
     * A credit note is a refund receipt pointing at the invoice's ZRA receipt number.
     *
     * @return array{0: array<string, mixed>, 1: Collection<int, ZraItem>}
     */
    private function buildCreditNotePayload(CreditNote $note, Company $company): array
    {
        if (! $note->invoice->zra_invc_no) {
            throw new RuntimeException(
                "Invoice {$note->invoice->invoice_number} has no VSDC invoice number, so the credit note cannot point at it. Submit the invoice to ZRA first."
            );
        }

        return $this->salesPayload($company, $note->items->load(['taxRate', 'goodsCode', 'serviceCode']), [
            // The refund points at the sale by the VSDC invoice number it was sent with.
            'orgInvcNo' => (int) $note->invoice->zra_invc_no,
            'cisInvcNo' => $note->credit_note_number,
            'rcptTyCd'  => 'R',
            'salesDt'   => $note->issue_date->format('Ymd'),
            'rfdRsnCd'  => $note->reason_code,
            'totAmt'    => (float) $note->total,
            'remark'    => $note->reason_note,
            'contact'   => $note->contact,
            'btmMsg'    => '',
            // A refund is settled the way the sale was.
            'pmtTyCd'   => $this->paymentType($note->invoice),
            'lpoNumber' => $note->invoice->reference,
            'prcOrdCd'  => $note->invoice->zra_purchase_code,
            'document'  => $note,
        ]);
    }

    /**
     * The saveSales body shared by sales receipts and refund receipts, and the items it refers to.
     *
     * @param  array{orgInvcNo: int, cisInvcNo: string, rcptTyCd: string, salesDt: string, rfdRsnCd: ?string, totAmt: float, remark: ?string, contact: ?Contact, btmMsg: string, pmtTyCd: string, lpoNumber: ?string, prcOrdCd: ?string, document: Invoice|CreditNote}  $doc
     */
    private function salesPayload(Company $company, Collection $items, array $doc): array
    {
        $confirmDt = now()->format('YmdHis');
        [$itemList, $taxBuckets, $zraItems] = $this->lineItems($company, $items, withSalesTaxFields: true);

        // Exports (C1) must say where the goods go; zero-rated LPO sales (C2) carry the LPO number.
        $destination = null;
        if ($taxBuckets['C1']['taxbl'] > 0) {
            $destination = app(ZraCodeBook::class)->countryCode($doc['contact']?->country);
            if (! $destination || $destination === 'ZM') {
                throw new RuntimeException(
                    "{$doc['cisInvcNo']} has export lines, so ZRA needs the destination country. Set the customer's country to a country outside Zambia (fetch the ZRA code lists first if you have not)."
                );
            }
        }
        $lpoNumber = $taxBuckets['C2']['taxbl'] > 0 ? trim((string) $doc['lpoNumber']) : '';
        if ($taxBuckets['C2']['taxbl'] > 0 && $lpoNumber === '') {
            throw new RuntimeException("{$doc['cisInvcNo']} has zero-rated LPO lines, so ZRA needs the LPO number. Put it in the invoice's reference.");
        }

        // Numbered last, once nothing above can refuse the document.
        $invcNo = $this->invoiceNumber($doc['document'], $company, 'sale');

        return [[
            'tpin'         => $company->tpin,
            'bhfId'        => $company->vsdc_bhf_id,
            'invcNo'       => $invcNo,
            'orgInvcNo'    => $doc['orgInvcNo'],
            // Our own document number, which newer VSDC versions receive alongside invcNo.
            'cisInvcNo'    => $doc['cisInvcNo'],
            'custTpin'     => $doc['contact']?->tpin,
            'custNm'       => $doc['contact'] ? mb_substr($doc['contact']->name, 0, 60) : null,
            // The buyer's ZRA purchase code: required by ZRA when the buyer is a business.
            'prcOrdCd'     => $doc['prcOrdCd'] ? mb_substr(trim($doc['prcOrdCd']), 0, 6) : null,
            'salesTyCd'    => 'N',
            'rcptTyCd'     => $doc['rcptTyCd'],
            'pmtTyCd'      => $doc['pmtTyCd'],
            'salesSttsCd'  => '02',   // approved
            'cfmDt'        => $confirmDt,
            'salesDt'      => $doc['salesDt'],
            'stockRlsDt'   => null,
            'cnclReqDt'    => null,
            'cnclDt'       => null,
            'rfdDt'        => $doc['rcptTyCd'] === 'R' ? $confirmDt : null,
            'rfdRsnCd'     => $doc['rfdRsnCd'],
            'totItemCnt'   => count($itemList),
            // The company's books are kept in one currency: ZMW unless set otherwise.
            'currencyTyCd'   => $company->currency ?: 'ZMW',
            'exchangeRt'     => 1,
            'destnCountryCd' => $destination,
            'lpoNumber'      => $lpoNumber !== '' ? mb_substr($lpoNumber, 0, 50) : null,
            ...$this->taxTotals($taxBuckets),
            'taxblAmtRvat' => 0,
            'taxblAmtTot'  => 0,
            'taxblAmtE'    => 0,
            'taxblAmtF'    => 0,
            'taxRtRvat'    => 16.0,
            'taxRtTot'     => 0.0,
            'taxRtE'       => 0.0,
            'taxRtF'       => 0.0,
            'taxAmtRvat'   => 0,
            'taxAmtTot'    => 0,
            'taxAmtE'      => 0,
            'taxAmtF'      => 0,
            'totTaxblAmt'  => array_sum(array_column($taxBuckets, 'taxbl')),
            'totTaxAmt'    => array_sum(array_column($taxBuckets, 'tax')),
            'totAmt'       => $doc['totAmt'],
            'prchrAcptcYn' => 'N',
            'remark'       => $doc['remark'] ? mb_substr($doc['remark'], 0, 400) : null,
            'regrId'       => 'admin',
            'regrNm'       => $company->name,
            'modrId'       => 'admin',
            'modrNm'       => $company->name,
            'receipt'      => [
                'custTpin'     => $doc['contact']?->tpin,
                'custMblNo'    => null,
                'rptNo'        => 1,
                'trdeNm'       => $company->name,
                'adrs'         => $company->address,
                'topMsg'       => 'Thank you for your business',
                'btmMsg'       => $doc['btmMsg'],
                'prchrAcptcYn' => 'N',
            ],
            'itemList' => $itemList,
        ], $zraItems];
    }

    /** @return array{0: array<string, mixed>, 1: Collection<int, ZraItem>} */
    private function buildPurchasePayload(Bill $bill, Company $company): array
    {
        [$itemList, $taxBuckets, $zraItems] = $this->lineItems($company, $bill->items->load(['taxRate', 'goodsCode', 'serviceCode']), withSalesTaxFields: false);
        $invcNo = $this->invoiceNumber($bill, $company, 'purchase');
        // The supplier's invoice number is a number to the VSDC; one with letters is left out.
        $supplierInvcNo = ctype_digit((string) $bill->bill_number) ? (int) $bill->bill_number : null;
        $fromZra = $bill->zraPurchase;

        return [[
            'tpin'         => $company->tpin,
            'bhfId'        => $company->vsdc_bhf_id,
            'invcNo'       => $invcNo,
            'orgInvcNo'    => 0,
            // The spec's field list says spplrTin, its sample spplrTpin: both are sent.
            'spplrTin'     => $bill->contact?->tpin,
            'spplrTpin'    => $bill->contact?->tpin,
            'spplrBhfId'   => $fromZra?->spplr_bhf_id,
            'spplrNm'      => $fromZra?->spplr_nm ?? ($bill->contact ? mb_substr($bill->contact->name, 0, 60) : null),
            'spplrInvcNo'  => $fromZra ? (int) $fromZra->spplr_invc_no : $supplierInvcNo,
            'regTyCd'      => 'M',
            'pchsTyCd'     => 'N',
            'rcptTyCd'     => 'P',
            'pmtTyCd'      => (float) $bill->amount_paid >= (float) $bill->total && (float) $bill->total > 0 ? '01' : '02',
            'pchsSttsCd'   => '02',
            'cfmDt'        => now()->format('YmdHis'),
            'pchsDt'       => $bill->issue_date->format('Ymd'),
            'totItemCnt'   => count($itemList),
            ...$this->taxTotals($taxBuckets),
            'totTaxblAmt'  => array_sum(array_column($taxBuckets, 'taxbl')),
            'totTaxAmt'    => array_sum(array_column($taxBuckets, 'tax')),
            'totAmt'       => (float) $bill->total,
            'remark'       => mb_substr(trim("Bill {$bill->bill_number}. ".($bill->notes ?? '')), 0, 400),
            'regrId'       => 'admin',
            'regrNm'       => $company->name,
            'modrId'       => 'admin',
            'modrNm'       => $company->name,
            'itemList'     => $itemList,
        ], $zraItems];
    }

    /**
     * The itemList of a document, its taxable and tax amounts per ZRA tax category,
     * and the ZRA items its lines are reported under (each with its permanent item code).
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, array{taxbl: float, tax: float}>, 2: Collection<int, ZraItem>}
     * @throws RuntimeException when a line has no ZRA classification code, or one ZRA does not list
     */
    private function lineItems(Company $company, Collection $items, bool $withSalesTaxFields): array
    {
        $taxBuckets = array_fill_keys(['A', 'B', 'C1', 'C2', 'C3', 'D'], ['taxbl' => 0.0, 'tax' => 0.0]);
        $itemList = [];
        $zraItems = collect();
        // Checked only once ZRA's list has been fetched; until then the VSDC is the judge.
        $checkClasses = ZraItemClass::query()->exists();

        foreach ($items->values() as $seq => $item) {
            $clsCd = $item->itemClsCd();
            if (! $clsCd) {
                throw new RuntimeException(
                    "Item \"{$item->description}\" is missing a ZRA classification code. Please assign a ZRA code to all line items before submitting."
                );
            }

            if ($checkClasses && ! ZraItemClass::where('item_cls_cd', $clsCd)->where('use_yn', true)->exists()) {
                throw new RuntimeException(
                    "Item \"{$item->description}\" has classification code {$clsCd}, which is not on ZRA's list of item classes. Choose another code for it."
                );
            }

            // No VAT rate on the line means an exempt supply.
            $taxCd = $item->taxRate?->zraVatCategory() ?? 'D';
            if (! isset($taxBuckets[$taxCd])) {
                throw new RuntimeException("Item \"{$item->description}\" uses VAT category {$taxCd}, which CloudOne cannot report to ZRA yet.");
            }

            $zraItem = $this->items->resolve($company, $item->product_id, (string) $item->item_type, $item->description, $clsCd, $taxCd, (float) $item->unit_price);
            $zraItems->push($zraItem);

            // splyAmt is quantity × price; the discount comes off it to give the taxable amount.
            $supply = round((float) $item->quantity * (float) $item->unit_price, 2);
            $taxbl  = (float) $item->subtotal;
            $taxAmt = (float) $item->tax_amount;

            $taxBuckets[$taxCd]['taxbl'] += $taxbl;
            $taxBuckets[$taxCd]['tax']   += $taxAmt;

            $line = [
                'itemSeq'   => $seq + 1,
                'itemCd'    => $zraItem->item_cd,
                'itemClsCd' => $clsCd,
                'itemNm'    => mb_substr($item->description, 0, 100),
                'bcd'       => null,
                'pkgUnitCd' => $zraItem->pkg_unit_cd,
                'pkg'       => 1,
                'qtyUnitCd' => $zraItem->qty_unit_cd,
                'qty'       => (float) $item->quantity,
                'prc'       => (float) $item->unit_price,
                'splyAmt'   => $supply,
                'dcRt'      => (float) $item->discount_percent,
                'dcAmt'     => round($supply - $taxbl, 2),
            ];

            if ($withSalesTaxFields) {
                $line += [
                    'isrccCd' => null,
                    'isrccNm' => null,
                    'isrcRt'  => null,
                    'isrcAmt' => null,
                ];
            }

            // The spec's field lists name the tax category taxTyCd and its samples vatCatCd
            // (with vatAmt beside taxAmt): both spellings are sent.
            $itemList[] = $line + [
                'taxTyCd'     => $taxCd,
                'vatCatCd'    => $taxCd,
                'iplCatCd'    => null,
                'tlCatCd'     => null,
                'exciseCatCd' => null,
                'taxblAmt'    => $taxbl,
                'taxAmt'      => $taxAmt,
                'vatAmt'      => $taxAmt,
                'totAmt'      => (float) $item->total,
            ];
        }

        return [$itemList, $taxBuckets, $zraItems];
    }

    /**
     * taxblAmtA…D, taxRtA…D and taxAmtA…D for a document.
     *
     * @param  array<string, array{taxbl: float, tax: float}>  $buckets
     * @return array<string, float>
     */
    private function taxTotals(array $buckets): array
    {
        $rates = ['A' => 16.0, 'B' => 16.0, 'C1' => 0.0, 'C2' => 0.0, 'C3' => 0.0, 'D' => 0.0];
        $out = [];

        foreach ($rates as $cat => $rate) {
            $out["taxblAmt{$cat}"] = $buckets[$cat]['taxbl'];
        }
        foreach ($rates as $cat => $rate) {
            $out["taxRt{$cat}"] = $rate;
        }
        foreach ($rates as $cat => $rate) {
            $out["taxAmt{$cat}"] = $buckets[$cat]['tax'];
        }

        return $out;
    }

    /**
     * The VSDC invoice number (invcNo) of a document: given once, from the company's
     * running number for sales and refunds or for purchases, and kept for resubmissions.
     */
    private function invoiceNumber(Invoice|CreditNote|Bill|ZraPurchase $document, Company $company, string $series): int
    {
        if ($document->zra_invc_no) {
            return (int) $document->zra_invc_no;
        }

        $column = $series === 'purchase' ? 'vsdc_last_pchs_invc_no' : 'vsdc_last_sale_invc_no';

        // A test run shows the number the document would get, without taking it.
        if ($this->previewNumbers) {
            return (int) $company->{$column} + 1;
        }

        return DB::transaction(function () use ($document, $company, $column) {
            $next = (int) Company::whereKey($company->id)->lockForUpdate()->value($column) + 1;
            Company::whereKey($company->id)->update([$column => $next]);
            $company->setAttribute($column, $next)->syncOriginalAttribute($column);
            $document->update(['zra_invc_no' => $next]);

            return $next;
        });
    }

    /**
     * How the sale was paid (pmtTyCd), as far as the books know when it is reported:
     * nothing received yet is a credit sale, part received is cash/credit, and a fully
     * paid invoice takes the payment method its payments were made with.
     */
    private function paymentType(Invoice $invoice): string
    {
        $paid = (float) $invoice->amount_paid;
        $owed = (float) $invoice->total - (float) $invoice->amount_credited - (float) $invoice->withholding_tax_amount;

        if ($paid <= 0) {
            return '02'; // credit
        }
        if ($paid + 0.005 < $owed) {
            return '03'; // cash/credit
        }

        $methods = $invoice->paymentAllocations()->with('payment:id,method')->get()
            ->pluck('payment.method')->filter()->unique()->values();

        // Payment methods as recorded here, to ZRA's payment types (01 cash … 07 other).
        return $methods->count() !== 1 ? '07' : match ($methods->first()) {
            'cash'                                      => '01',
            'cheque'                                    => '04',
            'airtel_money', 'mtn_money', 'zamtel_money' => '06',
            default                                     => '07', // bank transfer and anything else
        };
    }

    /**
     * Make a POST request to the VSDC and return the decoded JSON body.
     *
     * @throws RuntimeException
     */
    private function post(Company $company, string $path, array $payload, bool $lookup = false): array
    {
        $url = rtrim((string) $company->vsdc_url, '/') . $path;

        $response = Http::timeout(30)
            ->acceptJson()
            ->post($url, $payload);

        if ($response->failed()) {
            throw new RuntimeException(
                "VSDC request to {$path} failed with HTTP {$response->status()}: " . $response->body()
            );
        }

        $body = $response->json();

        $resultCd = (string) ($body['resultCd'] ?? '');

        // For a lookup, 001 ("no search result") just means nothing changed since lastReqDt.
        if ($resultCd !== '000' && ! ($lookup && $resultCd === '001')) {
            throw new RuntimeException(
                'VSDC returned error [' . ($body['resultCd'] ?? '?') . ']: ' . ($body['resultMsg'] ?? 'Unknown error')
            );
        }

        return $body;
    }

    /**
     * Like assertConfigured, but lets an invoice or bill through as a test run while the bridge
     * is in Log only mode and the device is not initialised yet.
     *
     * @return bool true for a test run
     */
    private function assertConfiguredOrTestRun(Company $company): bool
    {
        if ($company->isVsdcTestRun()) {
            return true;
        }

        $this->assertConfigured($company);

        return false;
    }

    /** True while a test run's payload is built: VSDC invoice numbers are shown, not taken. */
    private bool $previewNumbers = false;

    /**
     * @template T
     * @param  callable(): T  $build
     * @return T
     */
    private function withPreviewNumbers(bool $preview, callable $build): mixed
    {
        $this->previewNumbers = $preview;

        try {
            return $build();
        } finally {
            $this->previewNumbers = false;
        }
    }

    private function assertConfigured(Company $company): void
    {
        if (! $company->isVsdcReady()) {
            throw new RuntimeException('VSDC is not fully configured for this company. Please complete VSDC setup and initialize the device first.');
        }
    }
}
