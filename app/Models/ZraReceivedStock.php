<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A stock movement ZRA holds for the branch that another taxpayer reported, such
 * as goods a supplier released to it (stock/selectStockItems).
 */
class ZraReceivedStock extends Model
{
    protected $table = 'zra_received_stock';

    protected $fillable = [
        'company_id', 'cust_tpin', 'cust_bhf_id', 'sar_no', 'ocrn_dt', 'tot_item_cnt',
        'tot_taxbl_amt', 'tot_tax_amt', 'tot_amt', 'remark', 'items',
    ];

    protected $casts = [
        'ocrn_dt'       => 'date',
        'items'         => 'array',
        'tot_taxbl_amt' => 'decimal:2',
        'tot_tax_amt'   => 'decimal:2',
        'tot_amt'       => 'decimal:2',
    ];
}
