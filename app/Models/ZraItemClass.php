<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One of ZRA's item classification codes (from /itemClass/selectItemsClass). */
class ZraItemClass extends Model
{
    protected $fillable = ['item_cls_cd', 'item_cls_nm', 'item_cls_lvl', 'vat_cat_cd', 'mjr_tg_yn', 'use_yn'];

    protected $casts = [
        'item_cls_lvl' => 'integer',
        'mjr_tg_yn'    => 'boolean',
        'use_yn'       => 'boolean',
    ];
}
