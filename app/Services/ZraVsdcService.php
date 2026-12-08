<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\VsdcRequest;
use App\Services\Vsdc\VsdcBridgeQueue;
use App\Services\Vsdc\ZraItemRegistry;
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
    public const ENDPOINT_PURCHASE = '/trnsPurchase/savePurchase';

    public function __construct(
        private readonly VsdcBridgeQueue $bridge,
        private readonly ZraItemRegistry $items,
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
        $this->assertConfigured($company);

        $payload = $this->buildSalePayload($invoice, $company);

        if ($company->usesVsdcBridge()) {
            $this->bridge->enqueue($company, VsdcRequest::KIND_SALE, self::ENDPOINT_SALE, $payload, $invoice);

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

        $payload = $this->buildCreditNotePayload($note, $company);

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
        $this->assertConfigured($company);

        $payload = $this->buildPurchasePayload($bill, $company);

        if ($company->usesVsdcBridge()) {
            $this->bridge->enqueue($company, VsdcRequest::KIND_PURCHASE, self::ENDPOINT_PURCHASE, $payload, $bill);

            return null;
        }

        return $this->applyPurchase($bill, $this->post($company, self::ENDPOINT_PURCHASE, $payload));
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

        if ($resultCd !== '000') {
            $request->markFailed(
                "VSDC returned error [{$resultCd}]: ".($decoded['resultMsg'] ?? 'Unknown error'),
                $httpStatus,
                $decoded,
            );

            return;
        }

        if ($request->kind !== VsdcRequest::KIND_INITIALIZE && $request->document === null) {
            $request->markFailed('The VSDC accepted this request, but its document no longer exists to record the receipt on.', $httpStatus, $decoded);

            return;
        }

        DB::transaction(function () use ($request, $httpStatus, $decoded) {
            match ($request->kind) {
                VsdcRequest::KIND_INITIALIZE   => $this->applyInitialization($request->company, $decoded),
                VsdcRequest::KIND_SALE,
                VsdcRequest::KIND_CREDIT_NOTE  => $this->applySale($request->document, $decoded),
                VsdcRequest::KIND_PURCHASE     => $this->applyPurchase($request->document, $decoded),
            };

            $request->markSucceeded($httpStatus, $decoded);
        });
    }

    // ── Applying VSDC answers (shared by direct and bridge modes) ────────────

    private function applyInitialization(Company $company, array $response): array
    {
        $data = $response['data'] ?? [];

        $company->update([
            'vsdc_initialized' => true,
            'vsdc_sdc_id'      => $data['sdcId'] ?? null,
            'vsdc_mrc_no'      => $data['mrcNo'] ?? null,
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

        return $data;
    }

    // ── Payloads ──────────────────────────────────────────────────────────────

    private function buildSalePayload(Invoice $invoice, Company $company): array
    {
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
        ]);
    }

    /** A credit note is a refund receipt pointing at the invoice's ZRA receipt number. */
    private function buildCreditNotePayload(CreditNote $note, Company $company): array
    {
        return $this->salesPayload($company, $note->items->load(['taxRate', 'goodsCode', 'serviceCode']), [
            'orgInvcNo' => (int) $note->invoice->zra_rcpt_no,
            'cisInvcNo' => $note->credit_note_number,
            'rcptTyCd'  => 'R',
            'salesDt'   => $note->issue_date->format('Ymd'),
            'rfdRsnCd'  => $note->reason_code,
            'totAmt'    => (float) $note->total,
            'remark'    => $note->reason_note,
            'contact'   => $note->contact,
            'btmMsg'    => '',
        ]);
    }

    /**
     * The saveSales body shared by sales receipts and refund receipts.
     *
     * @param  array{orgInvcNo: int, cisInvcNo: string, rcptTyCd: string, salesDt: string, rfdRsnCd: ?string, totAmt: float, remark: ?string, contact: ?Contact, btmMsg: string}  $doc
     */
    private function salesPayload(Company $company, Collection $items, array $doc): array
    {
        $confirmDt = now()->format('YmdHis');
        [$itemList, $taxBuckets] = $this->lineItems($company, $items, withSalesTaxFields: true);

        return [
            'tpin'         => $company->tpin,
            'bhfId'        => $company->vsdc_bhf_id,
            'orgInvcNo'    => $doc['orgInvcNo'],
            'cisInvcNo'    => $doc['cisInvcNo'],
            'custTpin'     => $doc['contact']?->tpin,
            'custNm'       => $doc['contact']?->name,
            'salesTyCd'    => 'N',
            'rcptTyCd'     => $doc['rcptTyCd'],
            'pmtTyCd'      => '01',   // cash; extend later if needed
            'salesSttsCd'  => '02',   // approved
            'cfmDt'        => $confirmDt,
            'salesDt'      => $doc['salesDt'],
            'stockRlsDt'   => null,
            'cnclReqDt'    => null,
            'cnclDt'       => null,
            'rfdDt'        => $doc['rcptTyCd'] === 'R' ? $confirmDt : null,
            'rfdRsnCd'     => $doc['rfdRsnCd'],
            'totItemCnt'   => count($itemList),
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
            'remark'       => $doc['remark'] ? mb_substr($doc['remark'], 0, 200) : null,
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
        ];
    }

    private function buildPurchasePayload(Bill $bill, Company $company): array
    {
        [$itemList, $taxBuckets] = $this->lineItems($company, $bill->items->load(['taxRate', 'goodsCode', 'serviceCode']), withSalesTaxFields: false);

        return [
            'tpin'         => $company->tpin,
            'bhfId'        => $company->vsdc_bhf_id,
            'orgInvcNo'    => 0,
            'spplrTpin'    => $bill->contact?->tpin,
            'spplrNm'      => $bill->contact?->name,
            'spplrInvcNo'  => $bill->bill_number,
            'regTyCd'      => 'M',
            'pchsTyCd'     => 'N',
            'rcptTyCd'     => 'P',
            'pmtTyCd'      => '01',
            'pchsSttsCd'   => '02',
            'cfmDt'        => now()->format('YmdHis'),
            'pchsDt'       => $bill->issue_date->format('Ymd'),
            'totItemCnt'   => count($itemList),
            ...$this->taxTotals($taxBuckets),
            'totTaxblAmt'  => array_sum(array_column($taxBuckets, 'taxbl')),
            'totTaxAmt'    => array_sum(array_column($taxBuckets, 'tax')),
            'totAmt'       => (float) $bill->total,
            'remark'       => $bill->notes ? mb_substr($bill->notes, 0, 200) : null,
            'regrId'       => 'admin',
            'regrNm'       => $company->name,
            'modrId'       => 'admin',
            'modrNm'       => $company->name,
            'itemList'     => $itemList,
        ];
    }

    /**
     * The itemList of a document, and its taxable and tax amounts per ZRA tax category.
     * Each line is reported under its item's permanent ZRA item code.
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, array{taxbl: float, tax: float}>}
     * @throws RuntimeException when a line has no ZRA classification code
     */
    private function lineItems(Company $company, Collection $items, bool $withSalesTaxFields): array
    {
        $taxBuckets = array_fill_keys(['A', 'B', 'C1', 'C2', 'C3', 'D'], ['taxbl' => 0.0, 'tax' => 0.0]);
        $itemList = [];

        foreach ($items->values() as $seq => $item) {
            $clsCd = $item->itemClsCd();
            if (! $clsCd) {
                throw new RuntimeException(
                    "Item \"{$item->description}\" is missing a ZRA classification code. Please assign a ZRA code to all line items before submitting."
                );
            }

            $zraItem = $this->items->resolve($company, $item->product_id, (string) $item->item_type, $item->description, $clsCd);

            $taxCd  = $this->mapTaxType($item->taxRate?->rate);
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
                'splyAmt'   => $taxbl,
                'dcRt'      => (float) $item->discount_percent,
                'dcAmt'     => round((float) $item->quantity * (float) $item->unit_price * ((float) $item->discount_percent / 100), 2),
            ];

            if ($withSalesTaxFields) {
                $line += [
                    'isrccCd'       => null,
                    'isrccNm'       => null,
                    'isrcRt'        => null,
                    'isrcAmt'       => null,
                    'vatCatCd'      => $taxCd,
                    'exciseTxCatCd' => null,
                ];
            }

            $itemList[] = $line + [
                'taxblAmt' => $taxbl,
                'taxAmt'   => $taxAmt,
                'totAmt'   => (float) $item->total,
            ];
        }

        return [$itemList, $taxBuckets];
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
     * Map a tax rate percentage to a ZRA VAT category code.
     *  16%        → A (Standard Rate)
     *  0%         → C3 (Zero-rated by nature)
     *  null/other → D (Exempt)
     */
    private function mapTaxType(?string $rate): string
    {
        if ($rate === null) {
            return 'D';
        }
        return match ((int) round((float) $rate)) {
            16 => 'A',
            0  => 'C3',
            default => 'D',
        };
    }

    /**
     * Make a POST request to the VSDC and return the decoded JSON body.
     *
     * @throws RuntimeException
     */
    private function post(Company $company, string $path, array $payload): array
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

        if (($body['resultCd'] ?? '') !== '000') {
            throw new RuntimeException(
                'VSDC returned error [' . ($body['resultCd'] ?? '?') . ']: ' . ($body['resultMsg'] ?? 'Unknown error')
            );
        }

        return $body;
    }

    private function assertConfigured(Company $company): void
    {
        if (! $company->isVsdcReady()) {
            throw new RuntimeException('VSDC is not fully configured for this company. Please complete VSDC setup and initialize the device first.');
        }
    }
}
