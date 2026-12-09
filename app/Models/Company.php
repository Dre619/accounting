<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Company extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'name',
        'tpin',
        'vat_number',
        'email',
        'phone',
        'address',
        'city',
        'country',
        'currency',
        'tax_regime',
        'financial_year_end',
        'invoice_prefix',
        'invoice_sequence',
        'logo_path',
        'trial_ends_at',
        'vsdc_url',
        'vsdc_bhf_id',
        'vsdc_dvc_srl_no',
        'vsdc_initialized',
        'vsdc_sdc_id',
        'vsdc_mrc_no',
        'vsdc_last_sale_invc_no',
        'vsdc_last_pchs_invc_no',
        'vsdc_status',
        'vsdc_last_seen_at',
        'zra_codes_synced_at',
        'zra_item_classes_synced_at',
        'vsdc_last_sar_no',
        'zra_branches_synced_at',
        'zra_items_synced_at',
        'zra_stock_moves_synced_at',
        'zra_purchases_synced_at',
        'zra_imports_synced_at',
        'zra_auto_submit',
        'vsdc_mode',
        'vsdc_bridge_seen_at',
        'vsdc_bridge_version',
        'vsdc_bridge_host',
        'vsdc_bridge_mode',
        'bank_name',
        'bank_account_name',
        'bank_account_number',
        'bank_branch',
        'bank_branch_code',
        'bank_swift_code',
        'mobile_money_provider',
        'mobile_money_number',
        'mobile_money_name',
        'payment_instructions',
    ];

    /** Field names that make up the invoice "Payment Details" section. */
    public const PAYMENT_DETAIL_FIELDS = [
        'bank_name', 'bank_account_name', 'bank_account_number',
        'bank_branch', 'bank_branch_code', 'bank_swift_code',
        'mobile_money_provider', 'mobile_money_number', 'mobile_money_name',
        'payment_instructions',
    ];

    public function hasBankDetails(): bool
    {
        return filled($this->bank_name) || filled($this->bank_account_number);
    }

    public function hasMobileMoneyDetails(): bool
    {
        return filled($this->mobile_money_number);
    }

    public function hasPaymentDetails(): bool
    {
        return $this->hasBankDetails()
            || $this->hasMobileMoneyDetails()
            || filled($this->payment_instructions);
    }

    protected $hidden = [
        'vsdc_bridge_token_hash',
        'vsdc_bridge_setup_code_hash',
    ];

    protected $casts = [
        'trial_ends_at'    => 'datetime',
        'vsdc_initialized' => 'boolean',
        'vsdc_last_seen_at'=> 'datetime',
        'vsdc_bridge_seen_at' => 'datetime',
        'vsdc_bridge_setup_expires_at' => 'datetime',
        'zra_codes_synced_at' => 'datetime',
        'zra_item_classes_synced_at' => 'datetime',
        'zra_branches_synced_at'     => 'datetime',
        'zra_items_synced_at'        => 'datetime',
        'zra_stock_moves_synced_at'  => 'datetime',
        'zra_purchases_synced_at' => 'datetime',
        'zra_imports_synced_at' => 'datetime',
        'zra_auto_submit' => 'boolean',
    ];

    /** How long a bridge setup code (and the installer carrying it) stays valid. */
    public const VSDC_SETUP_CODE_DAYS = 7;

    /** Setup code letters: no 0/O or 1/I, so a code read out over the phone can't be mistyped. */
    private const VSDC_SETUP_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function taxRates(): HasMany
    {
        return $this->hasMany(TaxRate::class);
    }

    public function accountCategories(): HasMany
    {
        return $this->hasMany(AccountCategory::class);
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class);
    }

    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function journalEntries(): HasMany
    {
        return $this->hasMany(JournalEntry::class);
    }

    public function zraItems(): HasMany
    {
        return $this->hasMany(ZraItem::class);
    }

    public function zraPurchases(): HasMany
    {
        return $this->hasMany(ZraPurchase::class);
    }

    public function zraImportItems(): HasMany
    {
        return $this->hasMany(ZraImportItem::class);
    }

    public function zraBranches(): HasMany
    {
        return $this->hasMany(ZraBranch::class)->orderBy('bhf_id');
    }

    public function zraStockReports(): HasMany
    {
        return $this->hasMany(ZraStockReport::class);
    }

    public function zraReceivedStock(): HasMany
    {
        return $this->hasMany(ZraReceivedStock::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function activeSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)
            ->whereIn('status', ['active', 'trialing'])
            ->where('ends_at', '>', now())
            ->latestOfMany();
    }

    public function subscriptionPayments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'company_users')
            ->withPivot('role', 'invited_by', 'joined_at', 'is_active')
            ->withTimestamps();
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(CompanyInvitation::class);
    }

    public function recurringInvoices(): HasMany
    {
        return $this->hasMany(RecurringInvoice::class);
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function warehouses(): HasMany
    {
        return $this->hasMany(Warehouse::class);
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function salesOrders(): HasMany
    {
        return $this->hasMany(SalesOrder::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function opportunities(): HasMany
    {
        return $this->hasMany(Opportunity::class);
    }

    public function defaultWarehouse(): HasOne
    {
        return $this->hasOne(Warehouse::class)->where('is_default', true);
    }

    public function payrollRuns(): HasMany
    {
        return $this->hasMany(PayrollRun::class);
    }

    public function allUsers(): \Illuminate\Support\Collection
    {
        // Owner + active company_users members
        $members = $this->members()->wherePivot('is_active', true)->get();
        $owner   = $this->owner;

        return $members->prepend($owner)->unique('id');
    }

    public function userCount(): int
    {
        return $this->members()->wherePivot('is_active', true)->count() + 1; // +1 for owner
    }

    /** Whether the company's plan includes a feature; a trial includes them all (as EnsurePlanFeature). */
    public function hasFeature(string $feature): bool
    {
        if ($this->isOnTrial()) {
            return true;
        }

        $plan = $this->activeSubscription?->plan;

        return $plan !== null && \App\Services\PlanFeatures::has($plan->slug, $feature);
    }

    public function isOnTrial(): bool
    {
        return $this->trial_ends_at !== null && now()->lt($this->trial_ends_at);
    }

    public function hasActiveSubscription(): bool
    {
        return $this->activeSubscription()->exists();
    }

    public function canAccess(): bool
    {
        return $this->isOnTrial() || $this->hasActiveSubscription();
    }

    /** True when the company files Turnover Tax instead of VAT + income tax. */
    public function isOnTurnoverTax(): bool
    {
        return $this->tax_regime === 'turnover';
    }

    /**
     * True while the bridge is in Log only mode and the device is not initialised yet: invoices
     * and bills can then be passed to the bridge as test runs, which it logs and never sends.
     */
    public function isVsdcTestRun(): bool
    {
        return $this->usesVsdcBridge()
            && $this->vsdc_bridge_mode === 'log'
            && $this->hasVsdcRoute()
            && (bool) $this->vsdc_bhf_id
            && ! $this->isVsdcReady();
    }

    /** True when documents go to ZRA, for real or as test runs: their lines then need ZRA codes. */
    public function usesZraCodes(): bool
    {
        return $this->isVsdcReady() || $this->isVsdcTestRun();
    }

    public function isVsdcReady(): bool
    {
        return (bool) $this->vsdc_initialized
            && $this->hasVsdcRoute()
            && (bool) $this->vsdc_bhf_id
            && (bool) $this->vsdc_sdc_id
            && (bool) $this->vsdc_mrc_no;
    }

    /** True when VSDC calls are relayed by a bridge agent on the client's network. */
    public function usesVsdcBridge(): bool
    {
        return $this->vsdc_mode === 'bridge';
    }

    /**
     * True when the server has a way to reach the VSDC: its URL in direct mode,
     * an issued agent token in bridge mode (the agent knows the VSDC's address).
     */
    public function hasVsdcRoute(): bool
    {
        return $this->usesVsdcBridge()
            ? (bool) $this->vsdc_bridge_token_hash
            : (bool) $this->vsdc_url;
    }

    /** True when the bridge agent has polled recently enough to be considered running. */
    public function vsdcBridgeOnline(): bool
    {
        return $this->vsdc_bridge_seen_at !== null
            && $this->vsdc_bridge_seen_at->gt(now()->subMinutes(2));
    }

    /**
     * Issue a new bridge agent token, replacing any earlier one. Only its hash is kept,
     * so the returned plain token must be shown to the admin now or never.
     */
    public function issueVsdcBridgeToken(): string
    {
        $token = 'cvb_'.Str::random(48);

        $this->forceFill([
            'vsdc_bridge_token_hash' => hash('sha256', $token),
            'vsdc_bridge_token_hint' => substr($token, -4),
        ])->save();

        return $token;
    }

    /**
     * Issue a one-time setup code, e.g. "K7QF-29XM", replacing any unused one. The bridge setup
     * wizard exchanges it for a bridge token, so nobody has to copy a token by hand.
     */
    public function issueVsdcBridgeSetupCode(): string
    {
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= self::VSDC_SETUP_CODE_ALPHABET[random_int(0, strlen(self::VSDC_SETUP_CODE_ALPHABET) - 1)];
        }

        $this->forceFill([
            'vsdc_bridge_setup_code_hash'  => hash('sha256', $code),
            'vsdc_bridge_setup_expires_at' => now()->addDays(self::VSDC_SETUP_CODE_DAYS),
        ])->save();

        return substr($code, 0, 4).'-'.substr($code, 4);
    }

    /** Find the company an unexpired setup code belongs to. Dashes, spaces and case are ignored. */
    public static function findByVsdcBridgeSetupCode(string $code): ?self
    {
        $code = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));

        if (strlen($code) !== 8) {
            return null;
        }

        return static::where('vsdc_bridge_setup_code_hash', hash('sha256', $code))
            ->where('vsdc_bridge_setup_expires_at', '>', now())
            ->first();
    }

    /**
     * Exchange the setup code for a new bridge token. The code can't be used again,
     * and any agent paired earlier stops working.
     */
    public function pairVsdcBridge(?string $hostname): string
    {
        $token = $this->issueVsdcBridgeToken();

        $this->forceFill([
            'vsdc_bridge_setup_code_hash'  => null,
            'vsdc_bridge_setup_expires_at' => null,
            'vsdc_bridge_host'             => $hostname ?: $this->vsdc_bridge_host,
        ])->save();

        return $token;
    }

    public static function findByVsdcBridgeToken(string $token): ?self
    {
        if ($token === '') {
            return null;
        }

        return static::where('vsdc_bridge_token_hash', hash('sha256', $token))->first();
    }

    public function vsdcRequests(): HasMany
    {
        return $this->hasMany(VsdcRequest::class);
    }

    /**
     * Next journal entry number for this company, e.g. "JNL-0007".
     *
     * Derived from the highest number ever issued INCLUDING soft-deleted entries:
     * journal_entries is soft-deleting but unique(company_id, entry_number) still
     * counts trashed rows, so numbering from a live count() reuses a taken slot
     * and raises a duplicate key error. The loop also steps over any gaps or
     * duplicates left by the previous count-based scheme.
     */
    public function nextJournalEntryNumber(): string
    {
        return $this->nextDocumentNumber(
            fn () => $this->journalEntries()->withTrashed(), 'entry_number', 'JNL-'
        );
    }

    /** Next purchase order number, e.g. "PO-0007". */
    public function nextPurchaseOrderNumber(): string
    {
        return $this->nextDocumentNumber(
            fn () => $this->purchaseOrders()->withTrashed(), 'po_number', 'PO-'
        );
    }

    /** Next credit note number, e.g. "CN-0007". */
    public function nextCreditNoteNumber(): string
    {
        return $this->nextDocumentNumber(
            fn () => $this->creditNotes(), 'credit_note_number', 'CN-'
        );
    }

    /** Next sales order / quotation number, e.g. "SO-0007". */
    public function nextSalesOrderNumber(): string
    {
        return $this->nextDocumentNumber(
            fn () => $this->salesOrders()->withTrashed(), 'order_number', 'SO-'
        );
    }

    /**
     * Sequential document numbering that survives deletion.
     *
     * Counting rows is unsafe: a soft delete lowers the count while the number
     * stays taken, and a force delete leaves a gap the count then reissues. So
     * take the highest number ever issued and step past anything already used.
     * Ordering by length first keeps it correct beyond four digits.
     *
     * @param  \Closure():\Illuminate\Database\Eloquent\Builder  $query
     */
    private function nextDocumentNumber(\Closure $query, string $column, string $prefix): string
    {
        $this->lockForNumbering();

        $last = $query()
            ->orderByRaw("LENGTH({$column}) DESC")
            ->orderBy($column, 'DESC')
            ->value($column);

        $next = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        while ($query()->where($column, $this->formatDocumentNumber($prefix, $next))->exists()) {
            $next++;
        }

        return $this->formatDocumentNumber($prefix, $next);
    }

    /**
     * Serialize document-number generation for this company.
     *
     * Two posts running at once could otherwise read the same "highest number"
     * and generate the same value, colliding on the unique index and failing the
     * whole posting. A row lock on the company makes concurrent generators queue:
     * the lock is held until the caller's transaction commits (all posting flows
     * run inside a transaction), by which point the first number is committed and
     * visible to the next waiter. Outside a transaction it is a harmless no-op —
     * and on sqlite (tests) lockForUpdate is a no-op regardless.
     */
    private function lockForNumbering(): void
    {
        static::whereKey($this->getKey())->lockForUpdate()->first();
    }

    private function formatDocumentNumber(string $prefix, int $sequence): string
    {
        return $prefix . str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Generate the next invoice number and increment the sequence.
     */
    public function nextInvoiceNumber(): string
    {
        $this->lockForNumbering();

        /** @var string $prefix */
        $prefix = $this->invoice_prefix;
        // Re-read the sequence from the locked row rather than trusting a possibly
        // stale in-memory value, so concurrent callers cannot mint the same number.
        $sequence = (int) static::whereKey($this->getKey())->value('invoice_sequence');
        $number = "{$prefix}-" . str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
        $this->increment('invoice_sequence');
        return $number;
    }
}
