<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * Reverses all or part of an issued invoice: lowers what the customer owes,
 * unwinds revenue and VAT, returns stock, and is reported to ZRA as a refund
 * receipt (rcptTyCd R) against the invoice's ZRA receipt.
 */
class CreditNote extends Model
{
    /**
     * Fallback refund reasons (rfdRsnCd), used until ZRA's own list has been fetched
     * from the VSDC (see reasons()). Not confirmed against ZRA: sync the codes before going live.
     */
    public const REASONS = [
        '01' => 'Missing quantity',
        '02' => 'Missing data',
        '03' => 'Damaged',
        '04' => 'Wasted',
        '05' => 'Raw material shortage',
        '06' => 'Refund',
        '07' => 'Wrong customer TPIN',
        '08' => 'Wrong customer name',
        '09' => 'Wrong amount or price',
        '10' => 'Wrong quantity',
        '11' => 'Wrong item(s)',
        '12' => 'Wrong tax type',
        '13' => 'Other reason',
    ];

    protected $fillable = [
        'company_id', 'invoice_id', 'contact_id', 'credit_note_number', 'issue_date',
        'reason_code', 'reason_note', 'subtotal', 'tax_amount', 'total', 'created_by',
        'zra_submitted_at', 'zra_rcpt_no', 'zra_internal_data', 'zra_rcpt_sign', 'zra_sdc_id', 'zra_mrc_no',
    ];

    protected $casts = [
        'issue_date'       => 'date',
        'subtotal'         => 'decimal:2',
        'tax_amount'       => 'decimal:2',
        'total'            => 'decimal:2',
        'zra_submitted_at' => 'datetime',
    ];

    protected $appends = ['reason_label'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CreditNoteItem::class)->orderBy('sort_order');
    }

    public function journalEntries(): MorphMany
    {
        return $this->morphMany(JournalEntry::class, 'sourceable');
    }

    /** The latest bridge request reporting this credit note to ZRA (bridge mode only). */
    public function vsdcRequest(): MorphOne
    {
        return $this->morphOne(VsdcRequest::class, 'document')->latestOfMany();
    }

    public function getReasonLabelAttribute(): string
    {
        return self::reasons()[$this->reason_code] ?? self::REASONS[$this->reason_code] ?? $this->reason_code;
    }

    /**
     * The refund reasons to offer, code => label: ZRA's own list when it has been
     * fetched from the VSDC, otherwise the built-in fallback.
     *
     * @return array<string, string>
     */
    public static function reasons(): array
    {
        return once(function () {
            $class = config('services.zra.refund_reason_class')
                ?: ZraCode::query()
                    ->where(fn ($q) => $q->where('cd_cls_nm', 'like', '%refund%')->orWhere('cd_cls_nm', 'like', '%credit note%'))
                    ->value('cd_cls');

            $codes = $class ? ZraCode::inClass((string) $class)->pluck('cd_nm', 'cd')->all() : [];

            return $codes ?: self::REASONS;
        });
    }

    /** Whether reasons() comes from ZRA's synced codes rather than the fallback. */
    public static function reasonsFromZra(): bool
    {
        return self::reasons() !== self::REASONS;
    }
}
