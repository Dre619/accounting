<?php

namespace App\Services\Vsdc;

use App\Models\Company;
use App\Models\VsdcRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Storage side of the VSDC bridge: requests wait here until the company's bridge
 * agent leases them, relays them to the VSDC on the client's network and reports back.
 * Interpreting the VSDC's answer is ZraVsdcService's job.
 */
class VsdcBridgeQueue
{
    /** How long the agent has to report a result before the request is handed out again. */
    public const LEASE_SECONDS = 120;

    /** The most requests handed to the agent per poll. */
    public const MAX_BATCH = 25;

    /**
     * Queue a request. An unfinished earlier request of the same kind for the same document
     * (e.g. one that failed and is being resubmitted) is replaced, so each document keeps one
     * row per kind and the new one goes to the back of the queue.
     *
     * @throws RuntimeException when the same call is already on its way to the VSDC
     */
    public function enqueue(Company $company, string $kind, string $endpoint, array $payload, ?Model $document = null, bool $testRun = false): VsdcRequest
    {
        $existing = VsdcRequest::query()
            ->where('company_id', $company->id)
            ->where('kind', $kind)
            ->when(
                $document,
                fn ($q) => $q->where('document_type', $document->getMorphClass())->where('document_id', $document->getKey()),
                fn ($q) => $q->whereNull('document_type'),
            )
            ->latest('id')
            ->first();

        if ($existing?->status === VsdcRequest::STATUS_DELIVERING) {
            throw new RuntimeException('This request is being delivered to the VSDC right now. Wait for the result before sending it again.');
        }

        // An unfinished earlier attempt is replaced rather than requeued in place: the agent
        // relays in id order, and a resubmitted document must come after anything queued
        // for it just now (e.g. registering its items with ZRA).
        if ($existing && $existing->status !== VsdcRequest::STATUS_SUCCEEDED) {
            $existing->delete();
        }

        $request = new VsdcRequest([
            'company_id' => $company->id,
            'kind'       => $kind,
            'endpoint'   => $endpoint,
            'payload'    => $payload,
            'status'     => VsdcRequest::STATUS_QUEUED,
            'dry_run'    => $testRun,
        ]);

        if ($document) {
            $request->document()->associate($document);
        }

        $request->save();

        return $request;
    }

    /**
     * Hand the agent the next requests that are due, oldest first, and lease them.
     * A request whose earlier lease expired is handed out again — unless it has used
     * up its attempts, in which case it is failed instead.
     *
     * @return Collection<int, VsdcRequest>
     */
    public function lease(Company $company, int $limit = self::MAX_BATCH): Collection
    {
        $limit = max(1, min($limit, self::MAX_BATCH));

        return DB::transaction(function () use ($company, $limit) {
            // Test runs are only for a bridge that logs: once it sends for real, drop those not yet logged.
            if ($company->vsdc_bridge_mode !== 'log') {
                VsdcRequest::query()
                    ->where('company_id', $company->id)
                    ->where('dry_run', true)
                    ->where(fn ($q) => $q
                        ->where('status', VsdcRequest::STATUS_QUEUED)
                        ->orWhere(fn ($q) => $q->where('status', VsdcRequest::STATUS_DELIVERING)->where('leased_until', '<', now())))
                    ->delete();
            }

            $due = VsdcRequest::query()
                ->where('company_id', $company->id)
                ->when($company->vsdc_bridge_mode !== 'log', fn ($q) => $q->where('dry_run', false))
                ->where(fn ($q) => $q
                    ->where(fn ($q) => $q
                        ->where('status', VsdcRequest::STATUS_QUEUED)
                        ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now())))
                    ->orWhere(fn ($q) => $q
                        ->where('status', VsdcRequest::STATUS_DELIVERING)
                        ->where('leased_until', '<', now())))
                ->orderBy('id')
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            return $due->filter(function (VsdcRequest $request) {
                if ($request->attempts >= VsdcRequest::MAX_ATTEMPTS) {
                    $request->markFailed('The bridge agent did not report a result for the last attempt.');

                    return false;
                }

                $request->update([
                    'status'       => VsdcRequest::STATUS_DELIVERING,
                    'attempts'     => $request->attempts + 1,
                    'leased_until' => now()->addSeconds(self::LEASE_SECONDS),
                ]);

                return true;
            })->values();
        });
    }

    /** Requeue every failed request of the company. Returns how many were requeued. */
    public function retryFailed(Company $company): int
    {
        return $this->requeueWithStatus($company, VsdcRequest::STATUS_FAILED);
    }

    /** Requeue every request the agent only logged, e.g. after switching it from log-only to sandbox. */
    public function resendLogged(Company $company): int
    {
        return $this->requeueWithStatus($company, VsdcRequest::STATUS_LOGGED);
    }

    private function requeueWithStatus(Company $company, string $status): int
    {
        // A test run is never sent for real: the document is submitted again instead.
        $requests = $company->vsdcRequests()->where('status', $status)->where('dry_run', false)->get();

        $requests->each(fn (VsdcRequest $request) => $request->requeue($request->payload));

        return $requests->count();
    }

    /** @return array{queued: int, delivering: int, failed: int, logged: int, succeeded_today: int} */
    public function stats(Company $company): array
    {
        $counts = $company->vsdcRequests()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'queued'          => (int) ($counts[VsdcRequest::STATUS_QUEUED] ?? 0),
            'delivering'      => (int) ($counts[VsdcRequest::STATUS_DELIVERING] ?? 0),
            'failed'          => (int) ($counts[VsdcRequest::STATUS_FAILED] ?? 0),
            'logged'          => (int) ($counts[VsdcRequest::STATUS_LOGGED] ?? 0),
            'succeeded_today' => $company->vsdcRequests()
                ->where('status', VsdcRequest::STATUS_SUCCEEDED)
                ->where('completed_at', '>=', today())
                ->count(),
        ];
    }
}
