<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/** A line of a customs declaration ZRA cleared for this company, waiting to be accepted or rejected. */
class ZraImportItem extends Model
{
    /** ZRA code list 4.18 */
    public const UNSENT = '1';
    public const WAITING = '2';
    public const APPROVED = '3';
    public const CANCELLED = '4';

    protected $fillable = [
        'company_id', 'task_cd', 'dcl_de', 'item_seq', 'dcl_no', 'hs_cd', 'item_nm', 'orgn_nat_cd', 'expt_nat_cd',
        'pkg', 'pkg_unit_cd', 'qty', 'qty_unit_cd', 'tot_wt', 'net_wt', 'spplr_nm', 'agnt_nm',
        'invc_fcur_amt', 'invc_fcur_cd', 'invc_fcur_excrt', 'status', 'product_id', 'remark', 'decided_at',
    ];

    protected $casts = [
        'decided_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function vsdcRequest(): MorphOne
    {
        return $this->morphOne(VsdcRequest::class, 'document')->latestOfMany();
    }

    /** Still waiting for the company's answer: not yet approved or cancelled. */
    public function isOpen(): bool
    {
        return in_array($this->status, [self::UNSENT, self::WAITING], true);
    }
}
