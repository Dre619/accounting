<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\VsdcRequest;
use App\Services\Vsdc\VsdcBridgeQueue;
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

    public function __construct(private readonly VsdcBridgeQueue $bridge) {}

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
                VsdcRequest::KIND_INITIALIZE => $this->applyInitialization($request->company, $decoded),
                VsdcRequest::KIND_SALE       => $this->applySale($request->document, $decoded),
                VsdcRequest::KIND_PURCHASE   => $this->applyPurchase($request->document, $decoded),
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

    private function applySale(Invoice $invoice, array $response): array
    {
        $data = $response['data'] ?? [];

        $invoice->update([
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

    // ── Private helpers ───────────────────────────────────────────────────────

    private function buildSalePayload(Invoice $invoice, Company $company): array
    {
        $items     = $invoice->items->load(['taxRate', 'goodsCode', 'serviceCode']);
        $issueDt   = $invoice->issue_date->format('Ymd');
        $confirmDt = now()->format('YmdHis');

        // Aggregate taxable + tax amounts per ZRA tax category
        $taxBuckets = ['A' => ['taxbl' => 0.0, 'tax' => 0.0],
                       'B' => ['taxbl' => 0.0, 'tax' => 0.0],
                       'C1'=> ['taxbl' => 0.0, 'tax' => 0.0],
                       'C2'=> ['taxbl' => 0.0, 'tax' => 0.0],
                       'C3'=> ['taxbl' => 0.0, 'tax' => 0.0],
                       'D' => ['taxbl' => 0.0, 'tax' => 0.0]];

        $itemList = [];
        foreach ($items as $seq => $item) {
            $clsCd = $item->itemClsCd();
            if (! $clsCd) {
                throw new RuntimeException(
                    "Item \"{$item->description}\" is missing a ZRA classification code. Please assign a ZRA code to all line items before submitting."
                );
            }

            $taxCd  = $this->mapTaxType($item->taxRate?->rate);
            $taxbl  = (float) $item->subtotal;
            $taxAmt = (float) $item->tax_amount;

            $taxBuckets[$taxCd]['taxbl'] += $taxbl;
            $taxBuckets[$taxCd]['tax']   += $taxAmt;

            $itemList[] = [
                'itemSeq'       => $seq + 1,
                'itemCd'        => $this->itemCode($seq + 1),
                'itemClsCd'     => $clsCd,
                'itemNm'        => mb_substr($item->description, 0, 100),
                'bcd'           => null,
                'pkgUnitCd'     => 'NT',
                'pkg'           => 1,
                'qtyUnitCd'     => 'BA',
                'qty'           => (float) $item->quantity,
                'prc'           => (float) $item->unit_price,
                'splyAmt'       => $taxbl,
                'dcRt'          => (float) $item->discount_percent,
                'dcAmt'         => round((float) $item->quantity * (float) $item->unit_price * ((float) $item->discount_percent / 100), 2),
                'isrccCd'       => null,
                'isrccNm'       => null,
                'isrcRt'        => null,
                'isrcAmt'       => null,
                'vatCatCd'      => $taxCd,
                'exciseTxCatCd' => null,
                'taxblAmt'      => $taxbl,
                'taxAmt'        => $taxAmt,
                'totAmt'        => (float) $item->total,
            ];
        }

        $totTaxblAmt = array_sum(array_column($taxBuckets, 'taxbl'));
        $totTaxAmt   = array_sum(array_column($taxBuckets, 'tax'));

        return [
            'tpin'         => $company->tpin,
            'bhfId'        => $company->vsdc_bhf_id,
            'orgInvcNo'    => 0,
            'cisInvcNo'    => $invoice->invoice_number,
            'custTpin'     => $invoice->contact?->tpin,
            'custNm'       => $invoice->contact?->name,
            'salesTyCd'    => 'N',
            'rcptTyCd'     => 'S',
            'pmtTyCd'      => '01',   // cash; extend later if needed
            'salesSttsCd'  => '02',   // approved
            'cfmDt'        => $confirmDt,
            'salesDt'      => $issueDt,
            'stockRlsDt'   => null,
            'cnclReqDt'    => null,
            'cnclDt'       => null,
            'rfdDt'        => null,
            'rfdRsnCd'     => null,
            'totItemCnt'   => count($itemList),
            'taxblAmtA'    => $taxBuckets['A']['taxbl'],
            'taxblAmtB'    => $taxBuckets['B']['taxbl'],
            'taxblAmtC1'   => $taxBuckets['C1']['taxbl'],
            'taxblAmtC2'   => $taxBuckets['C2']['taxbl'],
            'taxblAmtC3'   => $taxBuckets['C3']['taxbl'],
            'taxblAmtD'    => $taxBuckets['D']['taxbl'],
            'taxblAmtRvat' => 0,
            'taxblAmtTot'  => 0,
            'taxblAmtE'    => 0,
            'taxblAmtF'    => 0,
            'taxRtA'       => 16.0,
            'taxRtB'       => 16.0,
            'taxRtC1'      => 0.0,
            'taxRtC2'      => 0.0,
            'taxRtC3'      => 0.0,
            'taxRtD'       => 0.0,
            'taxRtRvat'    => 16.0,
            'taxRtTot'     => 0.0,
            'taxRtE'       => 0.0,
            'taxRtF'       => 0.0,
            'taxAmtA'      => $taxBuckets['A']['tax'],
            'taxAmtB'      => $taxBuckets['B']['tax'],
            'taxAmtC1'     => $taxBuckets['C1']['tax'],
            'taxAmtC2'     => $taxBuckets['C2']['tax'],
            'taxAmtC3'     => $taxBuckets['C3']['tax'],
            'taxAmtD'      => $taxBuckets['D']['tax'],
            'taxAmtRvat'   => 0,
            'taxAmtTot'    => 0,
            'taxAmtE'      => 0,
            'taxAmtF'      => 0,
            'totTaxblAmt'  => $totTaxblAmt,
            'totTaxAmt'    => $totTaxAmt,
            'totAmt'       => (float) $invoice->total,
            'prchrAcptcYn' => 'N',
            'remark'       => $invoice->notes ? mb_substr($invoice->notes, 0, 200) : null,
            'regrId'       => 'admin',
            'regrNm'       => $company->name,
            'modrId'       => 'admin',
            'modrNm'       => $company->name,
            'receipt'      => [
                'custTpin'     => $invoice->contact?->tpin,
                'custMblNo'    => null,
                'rptNo'        => 1,
                'trdeNm'       => $company->name,
                'adrs'         => $company->address,
                'topMsg'       => 'Thank you for your business',
                'btmMsg'       => $invoice->footer ?? '',
                'prchrAcptcYn' => 'N',
            ],
            'itemList' => $itemList,
        ];
    }

    private function buildPurchasePayload(Bill $bill, Company $company): array
    {
        $items     = $bill->items->load(['taxRate', 'goodsCode', 'serviceCode']);
        $issueDt   = $bill->issue_date->format('Ymd');
        $confirmDt = now()->format('YmdHis');

        $taxBuckets = ['A' => ['taxbl' => 0.0, 'tax' => 0.0],
                       'B' => ['taxbl' => 0.0, 'tax' => 0.0],
                       'C1'=> ['taxbl' => 0.0, 'tax' => 0.0],
                       'C2'=> ['taxbl' => 0.0, 'tax' => 0.0],
                       'C3'=> ['taxbl' => 0.0, 'tax' => 0.0],
                       'D' => ['taxbl' => 0.0, 'tax' => 0.0]];

        $itemList = [];
        foreach ($items as $seq => $item) {
            $clsCd = $item->itemClsCd();
            if (! $clsCd) {
                throw new RuntimeException(
                    "Item \"{$item->description}\" is missing a ZRA classification code. Please assign a ZRA code to all line items before submitting."
                );
            }

            $taxCd  = $this->mapTaxType($item->taxRate?->rate);
            $taxbl  = (float) $item->subtotal;
            $taxAmt = (float) $item->tax_amount;

            $taxBuckets[$taxCd]['taxbl'] += $taxbl;
            $taxBuckets[$taxCd]['tax']   += $taxAmt;

            $itemList[] = [
                'itemSeq'       => $seq + 1,
                'itemCd'        => $this->itemCode($seq + 1),
                'itemClsCd'     => $clsCd,
                'itemNm'        => mb_substr($item->description, 0, 100),
                'bcd'           => null,
                'pkgUnitCd'     => 'NT',
                'pkg'           => 1,
                'qtyUnitCd'     => 'BA',
                'qty'           => (float) $item->quantity,
                'prc'           => (float) $item->unit_price,
                'splyAmt'       => $taxbl,
                'dcRt'          => (float) $item->discount_percent,
                'dcAmt'         => round((float) $item->quantity * (float) $item->unit_price * ((float) $item->discount_percent / 100), 2),
                'taxblAmt'      => $taxbl,
                'taxAmt'        => $taxAmt,
                'totAmt'        => (float) $item->total,
            ];
        }

        $totTaxblAmt = array_sum(array_column($taxBuckets, 'taxbl'));
        $totTaxAmt   = array_sum(array_column($taxBuckets, 'tax'));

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
            'cfmDt'        => $confirmDt,
            'pchsDt'       => $issueDt,
            'totItemCnt'   => count($itemList),
            'taxblAmtA'    => $taxBuckets['A']['taxbl'],
            'taxblAmtB'    => $taxBuckets['B']['taxbl'],
            'taxblAmtC1'   => $taxBuckets['C1']['taxbl'],
            'taxblAmtC2'   => $taxBuckets['C2']['taxbl'],
            'taxblAmtC3'   => $taxBuckets['C3']['taxbl'],
            'taxblAmtD'    => $taxBuckets['D']['taxbl'],
            'taxRtA'       => 16.0,
            'taxRtB'       => 16.0,
            'taxRtC1'      => 0.0,
            'taxRtC2'      => 0.0,
            'taxRtC3'      => 0.0,
            'taxRtD'       => 0.0,
            'taxAmtA'      => $taxBuckets['A']['tax'],
            'taxAmtB'      => $taxBuckets['B']['tax'],
            'taxAmtC1'     => $taxBuckets['C1']['tax'],
            'taxAmtC2'     => $taxBuckets['C2']['tax'],
            'taxAmtC3'     => $taxBuckets['C3']['tax'],
            'taxAmtD'      => $taxBuckets['D']['tax'],
            'totTaxblAmt'  => $totTaxblAmt,
            'totTaxAmt'    => $totTaxAmt,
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
     * Generate a simple ZRA item code: ZM2NTBA + zero-padded sequence.
     */
    private function itemCode(int $seq): string
    {
        return 'ZM2NTBA' . str_pad((string) $seq, 7, '0', STR_PAD_LEFT);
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
