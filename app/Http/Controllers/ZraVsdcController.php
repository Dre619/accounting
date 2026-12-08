<?php

namespace App\Http\Controllers;

use App\Jobs\SubmitZraSaleJob;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\VsdcRequest;
use App\Models\ZraCode;
use App\Models\ZraItemClass;
use App\Services\Vsdc\VsdcBridgeInstaller;
use App\Services\Vsdc\VsdcBridgeQueue;
use App\Services\Vsdc\VsdcBridgeStatus;
use App\Services\ZraVsdcService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ZraVsdcController extends Controller
{
    public function __construct(
        private readonly ZraVsdcService $vsdc,
        private readonly VsdcBridgeQueue $bridgeQueue,
        private readonly VsdcBridgeInstaller $bridgeInstaller,
        private readonly VsdcBridgeStatus $bridgeStatus,
    ) {}

    /**
     * The company's ZRA Smart Invoice page: device settings, initialization and,
     * when connected through the bridge, the bridge's status and setup.
     * Everyone in the company can look; only the owner and admins can change things.
     */
    public function index(Request $request): Response
    {
        $company = $request->user()->currentCompany;

        return Inertia::render('zra/Index', [
            'company' => $company->only([
                'name', 'tpin',
                'vsdc_mode', 'vsdc_url', 'vsdc_bhf_id', 'vsdc_dvc_srl_no',
                'vsdc_initialized', 'vsdc_sdc_id', 'vsdc_mrc_no',
                'vsdc_status', 'vsdc_last_seen_at', 'zra_auto_submit',
            ]),
            // The token itself is managed by CloudOne support on the admin side.
            'bridge'       => $company->usesVsdcBridge() ? Arr::except($this->bridgeStatus->for($company), ['token_hint']) : null,
            'canManage'    => $this->canManage($request, $company),
            'newSetupCode' => session('vsdc_bridge_setup_code'),
            'codeLists'    => [
                'codes_synced_at'        => $company->zra_codes_synced_at?->toIso8601String(),
                'item_classes_synced_at' => $company->zra_item_classes_synced_at?->toIso8601String(),
                'codes'                  => ZraCode::count(),
                'item_classes'           => ZraItemClass::count(),
                'waiting'                => $company->vsdcRequests()
                    ->whereIn('kind', [VsdcRequest::KIND_CODES, VsdcRequest::KIND_ITEM_CLASSES])
                    ->whereIn('status', [VsdcRequest::STATUS_QUEUED, VsdcRequest::STATUS_DELIVERING])
                    ->exists(),
            ],
            'branchData' => [
                'synced_at' => $company->zra_branches_synced_at?->toIso8601String(),
                'branches'  => $company->zraBranches()->get(['bhf_id', 'bhf_nm', 'bhf_stts_cd', 'hq', 'location', 'mgr_nm']),
                'items'     => [
                    'registered' => $company->zraItems()->whereNotNull('registered_at')->count(),
                    'confirmed'  => $company->zraItems()->whereNotNull('zra_confirmed_at')->count(),
                ],
                'received'  => $company->zraReceivedStock()->latest('ocrn_dt')->limit(10)
                    ->get(['cust_tpin', 'sar_no', 'ocrn_dt', 'tot_item_cnt', 'tot_amt', 'remark']),
                'waiting'   => $company->vsdcRequests()
                    ->whereIn('kind', [VsdcRequest::KIND_BRANCHES, VsdcRequest::KIND_ITEMS, VsdcRequest::KIND_STOCK_MOVES])
                    ->whereIn('status', [VsdcRequest::STATUS_QUEUED, VsdcRequest::STATUS_DELIVERING])
                    ->exists(),
            ],
            'incoming' => [
                'purchases' => $company->zraPurchases()->where('status', 'pending')->whereNull('bill_id')->count(),
                'imports'   => $company->zraImportItems()->whereIn('status', ['1', '2'])->count(),
            ],
            'stock' => [
                'reported'      => $company->zraStockReports()->whereNotNull('reported_at')->count(),
                'waiting'       => $company->zraStockReports()->whereNull('reported_at')->count(),
                'products'      => $company->products()->where('type', 'inventory')->whereNotNull('zra_stock_since')->count(),
                'unclassified'  => $company->products()->where('type', 'inventory')->whereNull('cls_code_id')->count(),
                'recent'        => $company->zraStockReports()->with('vsdcRequest')->latest('sar_no')->limit(10)->get()
                    ->map(fn (\App\Models\ZraStockReport $r) => [
                        'sar_no'      => $r->sar_no,
                        'type'        => \App\Models\ZraStockReport::TYPES[$r->sar_ty_cd] ?? $r->sar_ty_cd,
                        'date'        => $r->ocrn_dt->toDateString(),
                        'remark'      => $r->remark,
                        'reported_at' => $r->reported_at?->toIso8601String(),
                        'status'      => $r->reported_at ? 'reported' : ($r->vsdcRequest?->status ?? 'waiting'),
                    ]),
            ],
        ]);
    }

    /** Turn automatic submission of issued invoices and approved bills on or off. */
    public function autoSubmit(Request $request): RedirectResponse
    {
        $company = $this->managedCompany($request);
        $on = $request->validate(['on' => ['required', 'boolean']])['on'];
        $company->update(['zra_auto_submit' => $on]);

        return back()->with('success', $on
            ? 'Invoices are now sent to ZRA when issued, and bills when approved.'
            : 'Automatic sending is off: use Submit to ZRA on each invoice and bill.');
    }

    /** Fetch the company's branches, its items on ZRA and stock reported to it. */
    public function syncBranchData(Request $request): RedirectResponse
    {
        $company = $this->managedCompany($request);

        try {
            $result = $this->vsdc->syncBranchData($company);
        } catch (RuntimeException $e) {
            return back()->withErrors(['zra_branch_data' => $e->getMessage()]);
        }

        return back()->with('success', $result === null
            ? 'Queued. The VSDC bridge will fetch your branches, items and stock from ZRA.'
            : "Fetched from ZRA: {$result['branches']} branch(es), {$result['items']} item(s), {$result['stock_moves']} stock movement(s).");
    }

    /** Report stock movements to ZRA now rather than at the next scheduled run. */
    public function reportStock(Request $request): RedirectResponse
    {
        $company = $this->managedCompany($request);

        try {
            $sent = $this->vsdc->reportStock($company);
        } catch (RuntimeException $e) {
            return back()->withErrors(['zra_stock' => $e->getMessage()]);
        }

        return back()->with('success', match (true) {
            $sent === 0                  => 'Stock on ZRA is up to date.',
            $company->usesVsdcBridge()   => "{$sent} stock document(s) queued. The VSDC bridge will report them to ZRA.",
            default                      => "{$sent} stock document(s) reported to ZRA.",
        });
    }

    /** Check a contact's TPIN with ZRA. */
    public function checkTaxpayer(Request $request, Contact $contact): RedirectResponse
    {
        abort_unless($contact->company_id === $request->user()->currentCompany->id, 403);

        try {
            $found = $this->vsdc->checkTaxpayer($contact);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', match (true) {
            $found === null => 'Queued. The VSDC bridge will check the TPIN with ZRA.',
            $found === []   => "ZRA has no taxpayer with TPIN {$contact->tpin}.",
            default         => 'ZRA knows this TPIN as '.($found['taxprNm'] ?? 'a registered taxpayer').'.',
        });
    }

    /** Fetch ZRA's standard codes and item classifications through the company's VSDC. */
    public function syncCodes(Request $request): RedirectResponse
    {
        $company = $this->managedCompany($request);

        try {
            $result = $this->vsdc->syncCodeLists($company);
        } catch (RuntimeException $e) {
            return back()->withErrors(['zra_codes' => $e->getMessage()]);
        }

        return back()->with('success', $result === null
            ? 'Code list refresh queued. The VSDC bridge will fetch them from ZRA.'
            : "ZRA code lists refreshed: {$result['codes']} code(s) and {$result['item_classes']} item class(es) updated.");
    }

    /**
     * Save the device details. Whether the company connects directly or through the
     * bridge is chosen by CloudOne support on the admin side, not here.
     */
    public function update(Request $request): RedirectResponse
    {
        $company = $this->managedCompany($request);
        $bridge = $company->usesVsdcBridge();

        $data = $request->validate([
            // In bridge mode the VSDC's address is set on the bridge, next to the VSDC.
            'vsdc_url'        => [$bridge ? 'exclude' : 'required', 'string', 'url', 'max:255'],
            'vsdc_bhf_id'     => ['required', 'string', 'max:3'],
            'vsdc_dvc_srl_no' => ['nullable', 'string', 'max:100'],
        ]);

        // Pointing at another device means it must be initialized again.
        $resetInit = $company->vsdc_initialized && (
            $company->vsdc_bhf_id !== $data['vsdc_bhf_id']
            || (! $bridge && $company->vsdc_url !== $data['vsdc_url'])
        );

        $company->update(array_merge($data, $resetInit ? [
            'vsdc_initialized'  => false,
            'vsdc_sdc_id'       => null,
            'vsdc_mrc_no'       => null,
            'vsdc_status'       => null,
            'vsdc_last_seen_at' => null,
        ] : []));

        return back()->with('success', 'ZRA Smart Invoice settings saved.'.($resetInit ? ' Initialize the device again.' : ''));
    }

    public function installer(Request $request): StreamedResponse
    {
        return $this->bridgeInstaller->download($this->managedCompany($request));
    }

    public function setupCode(Request $request): RedirectResponse
    {
        $company = $this->managedCompany($request);
        abort_unless($company->usesVsdcBridge(), 422, 'This company is not set up to use the VSDC bridge.');

        return back()
            ->with('vsdc_bridge_setup_code', $company->issueVsdcBridgeSetupCode())
            ->with('success', 'Setup code issued. It works once, within '.Company::VSDC_SETUP_CODE_DAYS.' days.');
    }

    public function retryFailed(Request $request): RedirectResponse
    {
        $count = $this->bridgeQueue->retryFailed($this->managedCompany($request));

        return back()->with('success', $count === 0 ? 'Nothing to retry.' : "{$count} request(s) queued again.");
    }

    public function resendLogged(Request $request): RedirectResponse
    {
        $company = $this->managedCompany($request);
        $count = $this->bridgeQueue->resendLogged($company);
        $testRuns = $company->vsdcRequests()->where('status', VsdcRequest::STATUS_LOGGED)->where('dry_run', true)->exists()
            ? ' Test runs are not resent: once the device is initialised, use Submit to ZRA on those invoices and bills.'
            : '';

        return back()->with('success', ($count === 0
            ? 'Nothing to resend.'
            : "{$count} logged request(s) queued again. Make sure the bridge is no longer in Log only mode.").$testRuns);
    }

    /**
     * Initialize the VSDC device for the current company.
     */
    public function initialize(Request $request): RedirectResponse
    {
        $company = $this->managedCompany($request);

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

        return back()->with('success', $invoice->company->isVsdcTestRun()
            ? "Invoice {$invoice->invoice_number}: ".\App\Services\Vsdc\ZraAutoSubmit::TEST_RUN
            : "Invoice {$invoice->invoice_number} queued. The VSDC bridge will submit it to ZRA.");
    }

    private function canManage(Request $request, Company $company): bool
    {
        return in_array($request->user()->roleInCompany($company->id), ['owner', 'admin'], true);
    }

    private function managedCompany(Request $request): Company
    {
        $company = $request->user()->currentCompany;
        abort_unless($this->canManage($request, $company), 403, 'Only the company owner or an admin can change ZRA Smart Invoice settings.');

        return $company;
    }
}
