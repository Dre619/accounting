<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\VsdcRequest;
use App\Services\Vsdc\VsdcBridgeInstaller;
use App\Services\Vsdc\VsdcBridgeQueue;
use App\Services\ZraVsdcService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompaniesController extends Controller
{
    public function __construct(
        private readonly ZraVsdcService $vsdc,
        private readonly VsdcBridgeQueue $bridgeQueue,
        private readonly VsdcBridgeInstaller $bridgeInstaller,
    ) {}

    public function index(): Response
    {
        $companies = Company::with(['owner', 'activeSubscription.plan'])
            ->withCount(['invoices', 'contacts'])
            ->latest()
            ->paginate(25);

        return Inertia::render('admin/companies/Index', [
            'companies' => $companies,
        ]);
    }

    public function vsdc(Company $company): Response
    {
        return Inertia::render('admin/companies/Vsdc', [
            'company' => $company->only([
                'id', 'name', 'tpin',
                'vsdc_mode', 'vsdc_url', 'vsdc_bhf_id', 'vsdc_dvc_srl_no',
                'vsdc_initialized', 'vsdc_sdc_id', 'vsdc_mrc_no',
                'vsdc_status', 'vsdc_last_seen_at',
            ]),
            'bridge' => [
                'has_token'  => (bool) $company->vsdc_bridge_token_hash,
                'token_hint' => $company->vsdc_bridge_token_hint,
                'online'     => $company->vsdcBridgeOnline(),
                'seen_at'    => $company->vsdc_bridge_seen_at?->toIso8601String(),
                'version'    => $company->vsdc_bridge_version,
                'host'       => $company->vsdc_bridge_host,
                'mode'       => $company->vsdc_bridge_mode,
                'server_url' => rtrim(config('app.url'), '/'),
                'download_available' => $this->bridgeInstaller->isAvailable(),
                'setup_code_expires_at' => $company->vsdc_bridge_setup_expires_at?->isFuture()
                    ? $company->vsdc_bridge_setup_expires_at->toIso8601String()
                    : null,
                'queue'      => $this->bridgeQueue->stats($company),
                'recent_failures' => $company->vsdcRequests()
                    ->where('status', VsdcRequest::STATUS_FAILED)
                    ->latest('completed_at')
                    ->limit(10)
                    ->get()
                    ->map(fn (VsdcRequest $r) => [
                        'id'           => $r->id,
                        'kind'         => $r->kind,
                        'reference'    => $r->payload['cisInvcNo'] ?? $r->payload['spplrInvcNo'] ?? null,
                        'error'        => $r->error,
                        'attempts'     => $r->attempts,
                        'completed_at' => $r->completed_at?->toIso8601String(),
                    ]),
            ],
            // Shown once, right after it was issued.
            'newBridgeToken' => session('vsdc_bridge_token'),
            'newSetupCode'   => session('vsdc_bridge_setup_code'),
        ]);
    }

    public function updateVsdc(Request $request, Company $company): RedirectResponse
    {
        $data = $request->validate([
            'vsdc_mode'       => ['required', Rule::in(['direct', 'bridge'])],
            // In bridge mode the VSDC's address is configured on the agent, next to the VSDC.
            'vsdc_url'        => ['nullable', 'required_if:vsdc_mode,direct', 'string', 'url', 'max:255'],
            'vsdc_bhf_id'     => ['required', 'string', 'max:3'],
            'vsdc_dvc_srl_no' => ['nullable', 'string', 'max:100'],
        ]);

        if ($data['vsdc_mode'] === 'bridge') {
            unset($data['vsdc_url']);
        }

        // Pointing at another device resets initialization so it must be re-initialized
        $resetInit = $company->vsdc_bhf_id !== $data['vsdc_bhf_id']
            || ($data['vsdc_mode'] === 'direct' && $company->vsdc_url !== $data['vsdc_url']);

        $company->update(array_merge($data, $resetInit ? [
            'vsdc_initialized' => false,
            'vsdc_sdc_id'      => null,
            'vsdc_mrc_no'      => null,
            'vsdc_status'      => null,
            'vsdc_last_seen_at'=> null,
        ] : []));

        return back()->with('success', 'VSDC settings saved.' . ($resetInit ? ' Device must be re-initialized.' : ''));
    }

    public function initializeVsdc(Company $company): RedirectResponse
    {
        try {
            $data = $this->vsdc->initialize($company);
        } catch (RuntimeException $e) {
            return back()->withErrors(['vsdc' => $e->getMessage()]);
        }

        return back()->with('success', $data === null
            ? 'Initialization queued. The bridge agent will send it to the VSDC on its next poll.'
            : 'VSDC device initialized successfully.');
    }

    /** Issue (or replace) the company's bridge agent token. The old token stops working at once. */
    public function issueBridgeToken(Company $company): RedirectResponse
    {
        $token = $company->issueVsdcBridgeToken();

        return back()
            ->with('vsdc_bridge_token', $token)
            ->with('success', 'Bridge token issued. Copy it now: it will not be shown again.');
    }

    public function retryBridgeFailures(Company $company): RedirectResponse
    {
        $count = $this->bridgeQueue->retryFailed($company);

        return back()->with('success', $count === 0 ? 'Nothing to retry.' : "{$count} request(s) queued again.");
    }

    public function resendBridgeLogged(Company $company): RedirectResponse
    {
        $count = $this->bridgeQueue->resendLogged($company);

        return back()->with('success', $count === 0
            ? 'Nothing to resend.'
            : "{$count} logged request(s) queued again. Make sure the bridge is no longer in log-only mode.");
    }

    /** Issue a one-time setup code to type into the bridge setup wizard. */
    public function issueBridgeSetupCode(Company $company): RedirectResponse
    {
        abort_unless($company->usesVsdcBridge(), 422, 'Switch the connection to Bridge first.');

        return back()
            ->with('vsdc_bridge_setup_code', $company->issueVsdcBridgeSetupCode())
            ->with('success', 'Setup code issued. It works once, within '.Company::VSDC_SETUP_CODE_DAYS.' days.');
    }

    /**
     * Download the bridge installer for this company: the agent with the server address
     * and a fresh one-time setup code built in. Issuing it replaces any unused setup code.
     */
    public function downloadBridgeInstaller(Company $company): StreamedResponse
    {
        abort_unless($company->usesVsdcBridge(), 422, 'Switch the connection to Bridge first.');
        abort_unless($this->bridgeInstaller->isAvailable(), 404, 'The bridge agent has not been built on this server. Run bridge/build.ps1.');

        $path = $this->bridgeInstaller->binaryPath();
        $trailer = $this->bridgeInstaller->trailer($company, $company->issueVsdcBridgeSetupCode());

        return response()->streamDownload(function () use ($path, $trailer) {
            readfile($path);
            echo $trailer;
        }, 'CloudOne-VSDC-Bridge-Setup.exe', [
            'Content-Type'   => 'application/vnd.microsoft.portable-executable',
            'Content-Length' => (string) (filesize($path) + strlen($trailer)),
        ]);
    }
}
