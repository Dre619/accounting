<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\VsdcRequest;
use App\Services\Vsdc\VsdcBridgeQueue;
use App\Services\ZraVsdcService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The API the CloudOne VSDC bridge agent talks to. The agent only ever calls out,
 * so nothing on the client's network has to be exposed to the internet:
 *
 *   POST /api/vsdc-bridge/pair               exchange a one-time setup code for a token (no token yet)
 *   GET  /api/vsdc-bridge/hello              check the token
 *   POST /api/vsdc-bridge/poll               heartbeat + lease the next jobs
 *   POST /api/vsdc-bridge/jobs/{id}/result   the VSDC's raw answer to one job, or "logged"
 */
class VsdcBridgeController extends Controller
{
    /** Seconds the agent should wait before polling again when there was nothing to do. */
    private const IDLE_POLL_SECONDS = 10;

    public function pair(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code'     => ['required', 'string', 'max:20'],
            'hostname' => ['nullable', 'string', 'max:100'],
        ]);

        $company = Company::findByVsdcBridgeSetupCode($data['code']);

        if (! $company) {
            return response()->json([
                'message' => 'This setup code is wrong or has expired. Ask your CloudOne administrator for a new one.',
            ], 422);
        }

        if (! $company->usesVsdcBridge()) {
            return response()->json([
                'message' => 'This company is not set to use a VSDC bridge yet. Ask your CloudOne administrator to switch it to Bridge.',
            ], 403);
        }

        $token = DB::transaction(fn () => $company->pairVsdcBridge($data['hostname'] ?? null));

        return response()->json([
            'token'     => $token,
            'company'   => $company->name,
            'tpin'      => $company->tpin,
            'branch_id' => $company->vsdc_bhf_id,
        ]);
    }

    public function hello(Request $request): JsonResponse
    {
        $company = $this->company($request);

        return response()->json([
            'company'     => $company->name,
            'tpin'        => $company->tpin,
            'branch_id'   => $company->vsdc_bhf_id,
            'initialized' => (bool) $company->vsdc_initialized,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function poll(Request $request, VsdcBridgeQueue $queue): JsonResponse
    {
        $data = $request->validate([
            'agent_version'  => ['nullable', 'string', 'max:30'],
            'hostname'       => ['nullable', 'string', 'max:100'],
            'mode'           => ['nullable', Rule::in(['log', 'sandbox', 'live'])],
            'vsdc_reachable' => ['nullable', 'boolean'],
            'max_jobs'       => ['nullable', 'integer', 'min:1', 'max:'.VsdcBridgeQueue::MAX_BATCH],
        ]);

        $company = $this->company($request);
        $this->recordHeartbeat($company, $data);

        $jobs = $queue->lease($company, $data['max_jobs'] ?? VsdcBridgeQueue::MAX_BATCH);

        return response()->json([
            'jobs' => $jobs->map(fn (VsdcRequest $job) => [
                'id'       => $job->id,
                'endpoint' => $job->endpoint,
                'payload'  => $job->payload,
                'attempt'  => $job->attempts,
            ])->all(),
            // Come straight back when there may be more work waiting.
            'poll_after_seconds' => $jobs->count() >= ($data['max_jobs'] ?? VsdcBridgeQueue::MAX_BATCH) ? 0 : self::IDLE_POLL_SECONDS,
        ]);
    }

    public function result(Request $request, int $job, ZraVsdcService $vsdc): JsonResponse
    {
        $data = $request->validate([
            'logged'      => ['nullable', 'boolean'],
            'http_status' => ['nullable', 'integer', 'min:100', 'max:599'],
            // Room for ZRA's code lists; the agent caps VSDC answers at 6 MiB.
            'body'        => ['nullable', 'string', 'max:8000000'],
            'error'       => ['nullable', 'string', 'max:2000'],
            'duration_ms' => ['nullable', 'integer', 'min:0'],
        ]);

        $vsdcRequest = VsdcRequest::where('company_id', $this->company($request)->id)->findOrFail($job);

        // Results are delivered at least once: the agent keeps a result until we acknowledge it.
        // A repeat for a request that already succeeded is acknowledged without being applied twice.
        if ($vsdcRequest->status !== VsdcRequest::STATUS_SUCCEEDED) {
            if ($data['logged'] ?? false) {
                $vsdcRequest->markLogged();
            } else {
                $vsdc->handleBridgeResult($vsdcRequest, $data['http_status'] ?? null, $data['body'] ?? null, $data['error'] ?? null);
            }
        }

        return response()->json(['status' => $vsdcRequest->fresh()->status]);
    }

    private function company(Request $request): Company
    {
        return $request->attributes->get('vsdcCompany');
    }

    private function recordHeartbeat(Company $company, array $data): void
    {
        $company->forceFill([
            'vsdc_bridge_seen_at' => now(),
            'vsdc_bridge_version' => $data['agent_version'] ?? $company->vsdc_bridge_version,
            'vsdc_bridge_host'    => $data['hostname'] ?? $company->vsdc_bridge_host,
            'vsdc_bridge_mode'    => $data['mode'] ?? $company->vsdc_bridge_mode,
        ]);

        if (array_key_exists('vsdc_reachable', $data) && $data['vsdc_reachable'] !== null) {
            $company->vsdc_status = $data['vsdc_reachable'] ? 'online' : 'offline';

            if ($data['vsdc_reachable']) {
                $company->vsdc_last_seen_at = now();
            }
        }

        $company->saveQuietly();
    }
}
