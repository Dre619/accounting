<?php

namespace App\Http\Controllers;

use App\Jobs\SubmitZraSaleJob;
use App\Models\Invoice;
use App\Services\ZraVsdcService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

class ZraVsdcController extends Controller
{
    public function __construct(private readonly ZraVsdcService $vsdc) {}

    /**
     * Initialize the VSDC device for the current company.
     */
    public function initialize(Request $request): RedirectResponse
    {
        $company = $request->user()->currentCompany;

        try {
            $data = $this->vsdc->initialize($company);
        } catch (RuntimeException $e) {
            return back()->withErrors(['vsdc' => $e->getMessage()]);
        }

        return back()->with('success', $data === null
            ? 'Initialization queued. The VSDC bridge will send it to the device.'
            : 'VSDC device initialised successfully.');
    }

    /**
     * Submit an invoice to ZRA via the VSDC: queued as a job in direct mode,
     * handed to the company's bridge agent in bridge mode.
     */
    public function submit(Request $request, Invoice $invoice): RedirectResponse
    {
        $company = $request->user()->currentCompany;

        abort_unless($invoice->company_id === $company->id, 403);
        abort_unless(in_array($invoice->status, ['sent', 'partial', 'paid']), 422, 'Only sent/partial/paid invoices can be submitted to ZRA.');
        abort_if((bool) $invoice->zra_submitted_at, 422, 'This invoice has already been submitted to ZRA.');

        if (! $company->usesVsdcBridge()) {
            SubmitZraSaleJob::dispatch($invoice);

            return back()->with('success', "Invoice {$invoice->invoice_number} queued for ZRA submission.");
        }

        abort_if((bool) $invoice->vsdcRequest?->isActive(), 422, 'This invoice is already waiting for the VSDC bridge.');

        try {
            $this->vsdc->submitSale($invoice->load(['company', 'contact', 'items.taxRate', 'items.goodsCode', 'items.serviceCode']));
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Invoice {$invoice->invoice_number} queued. The VSDC bridge will submit it to ZRA.");
    }
}
