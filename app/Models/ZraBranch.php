<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A branch of the company as ZRA holds it (branches/selectBranches). */
class ZraBranch extends Model
{
    protected $fillable = [
        'company_id', 'bhf_id', 'bhf_nm', 'bhf_stts_cd', 'hq', 'location', 'mgr_nm', 'mgr_tel_no', 'mgr_email',
    ];

    protected $casts = ['hq' => 'boolean'];
}
