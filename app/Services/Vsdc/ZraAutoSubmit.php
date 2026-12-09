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
    /** What a test run tells the person: the bridge logs the document and ZRA does not get it. */
    public const TEST_RUN = 'Test run: the VSDC Bridge is in Log only mode, so it will log what would be sent without sending it to ZRA. '
        .'Once the bridge is set to Sandbox or Live and the device is initialised, use Submit to ZRA.';

    public function __construct(private readonly ZraVsdcService $vsdc) {}

    /**
     * Checked before an invoice is issued or a bill approved: once issued it can no longer be
     * edited, so a line ZRA would refuse for want of a classification code is caught while it
     * is still a draft.
     *
     * @return string|null what to fix, or null when the document can go ahead
     */
    public function missingCode(Invoice|Bill $document): ?string
    {
        $company = $document->company;
        if (! $company->hasFeature('zra_vsdc') || ! $company->usesZraCodes()) {
            return null;
        }

        $line = $document->items()->whereNull('cls_code_id')->value('description');
        if ($line === null) {
            return null;
        }

        $what = $document instanceof Invoice ? 'invoice' : 'bill';

        return "Line \"{$line}\" has no ZRA classification code, which ZRA needs. Edit the {$what}, choose a code for that line, then try again.";
    }

    /** @return string|null a sentence for the person who issued it, or null when nothing was attempted */
    public function invoice(Invoice $invoice): ?string
    {
        $company = $invoice->company;
        if ($invoice->zra_submitted_at || $invoice->vsdcRequest?->isActive()) {
            return null;
        }
        if (! $this->applies($company)) {
            return $this->notReady($company);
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

        return $this->bridgeMessage($company);
    }

    /** @return string|null a sentence for the person who approved it, or null when nothing was attempted */
    public function bill(Bill $bill): ?string
    {
        $company = $bill->company;
        if ($bill->zra_submitted_at || $bill->vsdcRequest?->isActive()) {
            return null;
        }
        if (! $this->applies($company)) {
            return $this->notReady($company);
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

        return $this->bridgeMessage($company);
    }

    /**
     * Why a company that has started setting up Smart Invoice could not send, so a document is
     * never issued in silence. Null when it has not set ZRA up or has turned automatic sending off.
     */
    private function notReady(Company $company): ?string
    {
        if (! $company->zra_auto_submit || ! $company->hasFeature('zra_vsdc') || ! $company->hasVsdcRoute() || $company->isVsdcReady()) {
            return null;
        }


        return 'It was not sent to ZRA: the device is not initialised yet. '
            .'Initialise it on the ZRA Smart Invoice page, then use Submit to ZRA.';
    }

    private function applies(Company $company): bool
    {
        return (bool) $company->zra_auto_submit && ($company->isVsdcReady() || $company->isVsdcTestRun()) && $company->hasFeature('zra_vsdc');
    }

    private function bridgeMessage(Company $company): string
    {
        return $company->isVsdcTestRun() ? self::TEST_RUN : 'The VSDC bridge will send it to ZRA.';
    }
}
