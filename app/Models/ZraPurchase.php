<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/** A sale another taxpayer reported to ZRA with this company as the buyer, waiting to be accepted or rejected. */
class ZraPurchase extends Model
{
    public const PENDING = 'pending';
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';

    protected $fillable = [
        'company_id', 'spplr_tin', 'spplr_nm', 'spplr_bhf_id', 'spplr_invc_no', 'rcpt_ty_cd', 'pmt_ty_cd',
        'sales_dt', 'cfm_dt', 'tot_taxbl_amt', 'tot_tax_amt', 'tot_amt', 'remark', 'items',
        'status', 'bill_id', 'zra_invc_no', 'decided_at',
    ];

    protected $casts = [
        'sales_dt'   => 'date',
        'cfm_dt'     => 'datetime',
        'items'      => 'array',
        'decided_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function vsdcRequest(): MorphOne
    {
        return $this->morphOne(VsdcRequest::class, 'document')->latestOfMany();
    }
}
