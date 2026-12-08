<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One stock in/out document reported to ZRA (stock/saveStockItems): the stock
 * movements one invoice, bill, credit note or adjustment made, under the branch's
 * next stored-and-released number (sarNo).
 */
class ZraStockReport extends Model
{
    protected $fillable = [
        'company_id', 'sar_no', 'org_sar_no', 'sar_ty_cd', 'ocrn_dt',
        'sourceable_type', 'sourceable_id', 'remark', 'opening_lines', 'reported_at',
    ];

    protected $casts = [
        'ocrn_dt'     => 'date',
        'reported_at' => 'datetime',
        'opening_lines' => 'array',
        'sar_no'      => 'integer',
        'org_sar_no'  => 'integer',
    ];

    /** Stock in/out types (code list 4.15) by direction and CloudOne movement type. */
    public const TYPES = [
        '01' => 'Import',
        '02' => 'Purchase',
        '03' => 'Return in',
        '04' => 'Stock movement in',
        '05' => 'Processing in',
        '06' => 'Adjustment in',
        '11' => 'Sale',
        '12' => 'Return out',
        '13' => 'Stock movement out',
        '14' => 'Processing out',
        '15' => 'Discarding',
        '16' => 'Adjustment out',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function sourceable(): MorphTo
    {
        return $this->morphTo();
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function vsdcRequest(): MorphOne
    {
        return $this->morphOne(VsdcRequest::class, 'document')->latestOfMany();
    }

    public function isIncoming(): bool
    {
        return (int) $this->sar_ty_cd < 10;
    }
}
