<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An item as reported to ZRA, with the item code (itemCd) it keeps for good.
 * Created on first use by App\Services\Vsdc\ZraItemRegistry.
 */
class ZraItem extends Model
{
    protected $fillable = [
        'company_id', 'product_id', 'match_key', 'item_cd', 'item_nm', 'item_cls_cd',
        'item_ty_cd', 'pkg_unit_cd', 'qty_unit_cd', 'vat_cat_cd', 'dft_prc', 'registered_at',
        'zra_confirmed_at',
    ];

    protected $casts = [
        'registered_at' => 'datetime',
        'zra_confirmed_at' => 'datetime',
        'dft_prc'       => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
