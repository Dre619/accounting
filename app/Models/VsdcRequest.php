<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A call to a company's ZRA VSDC waiting to be relayed by its bridge agent.
 *
 * Lifecycle: queued → delivering (leased to the agent) → succeeded | failed.
 * A delivering request whose lease runs out without a result goes back to the agent.
 */
class VsdcRequest extends Model
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_DELIVERING = 'delivering';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED = 'failed';
    /** The agent is in log-only mode: it wrote the request to its log instead of sending it. */
    public const STATUS_LOGGED = 'logged';

    public const KIND_INITIALIZE = 'initialize';
    public const KIND_SALE = 'sale';
    public const KIND_PURCHASE = 'purchase';
    public const KIND_CREDIT_NOTE = 'credit_note';
    /** Registering an item (items/saveItems); its document is the ZraItem. */
    public const KIND_ITEM = 'item';
    /** Fetching ZRA's standard codes; no document. */
    public const KIND_CODES = 'codes';
    /** Fetching ZRA's item classifications; no document. */
    public const KIND_ITEM_CLASSES = 'item_classes';
    /** Reporting a stock in/out document (stock/saveStockItems); its document is the ZraStockReport. */
    public const KIND_STOCK_IO = 'stock_io';
    /** Reporting a product's quantity left (stockMaster/saveStockMaster); its document is the Product. */
    public const KIND_STOCK_MASTER = 'stock_master';
    /** Checking a TPIN with ZRA (customers/selectCustomer); its document is the Contact. */
    public const KIND_CUSTOMER = 'customer';
    /** Fetching the company's branches (branches/selectBranches); no document. */
    public const KIND_BRANCHES = 'branches';
    /** Fetching the items ZRA holds for the branch (items/selectItems); no document. */
    public const KIND_ITEMS = 'items';
    /** Fetching stock movements other taxpayers reported to the branch (stock/selectStockItems); no document. */
    public const KIND_STOCK_MOVES = 'stock_moves';
    public const KIND_PURCHASE_SALES = 'purchase_sales';
    public const KIND_PURCHASE_REJECT = 'purchase_reject';
    public const KIND_IMPORTS = 'imports';
    public const KIND_IMPORT_UPDATE = 'import_update';

    /** Deliveries allowed before a request stops being retried automatically. */
    public const MAX_ATTEMPTS = 8;

    /** Minutes to wait before attempt n+1 after attempt n failed to reach the VSDC. */
    private const BACKOFF_MINUTES = [1, 2, 5, 10, 30, 60, 120];

    protected $fillable = [
        'company_id', 'kind', 'endpoint', 'payload', 'status', 'dry_run', 'attempts',
        'next_attempt_at', 'leased_until', 'http_status', 'response', 'error', 'completed_at',
    ];

    protected $casts = [
        'payload'         => 'array',
        'response'        => 'array',
        'dry_run'         => 'boolean',
        'attempts'        => 'integer',
        'http_status'     => 'integer',
        'next_attempt_at' => 'datetime',
        'leased_until'    => 'datetime',
        'completed_at'    => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function document(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return array{status: string, attempts: int, error: string|null, next_attempt_at: string|null, updated_at: string|null} */
    public function toStatusArray(): array
    {
        return [
            'status'          => $this->status,
            'dry_run'         => (bool) $this->dry_run,
            'attempts'        => $this->attempts,
            'error'           => $this->error,
            'next_attempt_at' => $this->next_attempt_at?->toIso8601String(),
            'updated_at'      => $this->updated_at?->toIso8601String(),
        ];
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::STATUS_QUEUED, self::STATUS_DELIVERING], true);
    }

    public function markSucceeded(int $httpStatus, array $response): void
    {
        $this->update([
            'status'       => self::STATUS_SUCCEEDED,
            'http_status'  => $httpStatus,
            'response'     => $response,
            'error'        => null,
            'leased_until' => null,
            'completed_at' => now(),
        ]);
    }

    /** The agent logged the request without sending it. It can be resubmitted once the agent sends for real. */
    public function markLogged(): void
    {
        $this->update([
            'status'       => self::STATUS_LOGGED,
            'http_status'  => null,
            'response'     => null,
            'error'        => null,
            'leased_until' => null,
            'completed_at' => now(),
        ]);
    }

    /** The VSDC refused the request, or it ran out of attempts: needs a person to look at it. */
    public function markFailed(string $error, ?int $httpStatus = null, ?array $response = null): void
    {
        $this->update([
            'status'       => self::STATUS_FAILED,
            'http_status'  => $httpStatus,
            'response'     => $response,
            'error'        => $error,
            'leased_until' => null,
            'completed_at' => now(),
        ]);
    }

    /** The VSDC could not be reached: try again later, or give up after MAX_ATTEMPTS. */
    public function scheduleRetry(string $error, ?int $httpStatus = null): void
    {
        if ($this->attempts >= self::MAX_ATTEMPTS) {
            $this->markFailed("Gave up after {$this->attempts} attempts. Last error: {$error}", $httpStatus);

            return;
        }

        $delay = self::BACKOFF_MINUTES[min($this->attempts, count(self::BACKOFF_MINUTES)) - 1] ?? 1;

        $this->update([
            'status'          => self::STATUS_QUEUED,
            'http_status'     => $httpStatus,
            'error'           => $error,
            'leased_until'    => null,
            'next_attempt_at' => now()->addMinutes($delay),
        ]);
    }

    /** Put the request back at the front of the queue, e.g. after a person fixed the cause. */
    public function requeue(array $payload): void
    {
        $this->update([
            'payload'         => $payload,
            'status'          => self::STATUS_QUEUED,
            'attempts'        => 0,
            'next_attempt_at' => null,
            'leased_until'    => null,
            'http_status'     => null,
            'response'        => null,
            'error'           => null,
            'completed_at'    => null,
        ]);
    }
}
