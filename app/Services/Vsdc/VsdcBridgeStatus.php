<?php

namespace App\Services\Vsdc;

use App\Models\Company;
use App\Models\VsdcRequest;

/**
 * What the VSDC pages show about a company's bridge: connection, setup and queue.
 * Shared by the admin page and the company's own ZRA Smart Invoice page.
 */
class VsdcBridgeStatus
{
    public function __construct(
        private readonly VsdcBridgeQueue $queue,
        private readonly VsdcBridgeInstaller $installer,
    ) {}

    public function for(Company $company): array
    {
        return [
            'has_token'  => (bool) $company->vsdc_bridge_token_hash,
            'token_hint' => $company->vsdc_bridge_token_hint,
            'online'     => $company->vsdcBridgeOnline(),
            'seen_at'    => $company->vsdc_bridge_seen_at?->toIso8601String(),
            'version'    => $company->vsdc_bridge_version,
            'host'       => $company->vsdc_bridge_host,
            'mode'       => $company->vsdc_bridge_mode,
            'server_url' => rtrim((string) config('app.url'), '/'),
            'download_available' => $this->installer->isAvailable(),
            'setup_code_expires_at' => $company->vsdc_bridge_setup_expires_at?->isFuture()
                ? $company->vsdc_bridge_setup_expires_at->toIso8601String()
                : null,
            'queue'      => $this->queue->stats($company),
            'recent_failures' => $company->vsdcRequests()
                ->where('status', VsdcRequest::STATUS_FAILED)
                ->latest('completed_at')
                ->limit(10)
                ->get()
                ->map(fn (VsdcRequest $r) => [
                    'id'           => $r->id,
                    'kind'         => $r->kind,
                    'reference'    => $r->payload['cisInvcNo'] ?? $r->payload['spplrInvcNo'] ?? (isset($r->payload['sarNo']) ? 'Stock no. '.$r->payload['sarNo'] : null) ?? $r->payload['itemCd'] ?? $r->payload['custmTin'] ?? null,
                    'error'        => $r->error,
                    'attempts'     => $r->attempts,
                    'completed_at' => $r->completed_at?->toIso8601String(),
                ]),
        ];
    }
}
