<?php

namespace App\Services\Vsdc;

use App\Jobs\SubmitZraPurchaseJob;
use App\Jobs\SubmitZraSaleJob;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Invoice;
use App\Services\ZraVsdcService;
use RuntimeException;

/**
 * Sends an invoice to ZRA as it is issued, and a bill as it is approved, for companies on
 * Smart Invoice that leave automatic submission on. A document ZRA cannot take yet (a line
 * without a classification code, say) is still issued; the reason is shown and it can be
 * sent later with Submit to ZRA.
 */
class ZraAutoSubmit
{
    public function __construct(private readonly ZraVsdcService $vsdc) {}

    /** @return string|null a sentence for the person who issued it, or null when nothing was attempted */
    public function invoice(Invoice $invoice): ?string
    {
        $company = $invoice->company;
        if (! $this->applies($company) || $invoice->zra_submitted_at || $invoice->vsdcRequest?->isActive()) {
            return null;
        }

        if (! $company->usesVsdcBridge()) {
            SubmitZraSaleJob::dispatch($invoice);

            return 'It is being sent to ZRA.';
        }

        try {
            $this->vsdc->submitSale($invoice->load(['company', 'contact', 'items.taxRate', 'items.goodsCode', 'items.serviceCode']));
        } catch (RuntimeException $e) {
            return "It was not sent to ZRA: {$e->getMessage()}";
        }

        return 'The VSDC bridge will send it to ZRA.';
    }

    /** @return string|null a sentence for the person who approved it, or null when nothing was attempted */
    public function bill(Bill $bill): ?string
    {
        $company = $bill->company;
        if (! $this->applies($company) || $bill->zra_submitted_at || $bill->vsdcRequest?->isActive()) {
            return null;
        }

        if (! $company->usesVsdcBridge()) {
            SubmitZraPurchaseJob::dispatch($bill);

            return 'It is being sent to ZRA.';
        }

        try {
            $this->vsdc->submitPurchase($bill->load(['company', 'contact', 'zraPurchase', 'items.taxRate', 'items.goodsCode', 'items.serviceCode']));
        } catch (RuntimeException $e) {
            return "It was not sent to ZRA: {$e->getMessage()}";
        }

        return 'The VSDC bridge will send it to ZRA.';
    }

    private function applies(Company $company): bool
    {
        return (bool) $company->zra_auto_submit && $company->isVsdcReady() && $company->hasFeature('zra_vsdc');
    }
}
