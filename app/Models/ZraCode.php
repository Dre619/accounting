<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One of ZRA's standard codes (from /code/selectCodes): a code `cd` within a
 * code class `cd_cls`, e.g. a refund reason, a unit of measure or a payment type.
 */
class ZraCode extends Model
{
    protected $fillable = ['cd_cls', 'cd_cls_nm', 'cd', 'cd_nm', 'cd_desc', 'user_dfn_cd1', 'srt_ord', 'use_yn'];

    protected $casts = [
        'srt_ord' => 'integer',
        'use_yn'  => 'boolean',
    ];

    /** The codes of one class that are in use, in ZRA's order. */
    public function scopeInClass(Builder $query, string $class): Builder
    {
        return $query->where('cd_cls', $class)->where('use_yn', true)->orderBy('srt_ord')->orderBy('cd');
    }
}
