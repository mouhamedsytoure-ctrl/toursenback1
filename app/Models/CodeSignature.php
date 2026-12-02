<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CodeSignature extends Model
{
    protected $table = 'codes_signature';

    protected $fillable = ['signable_type', 'signable_id', 'code_hash', 'envoye_a', 'expire_le', 'tentatives', 'utilise_le', 'demande_par'];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'expire_le'  => 'datetime',
        'utilise_le' => 'datetime',
        'tentatives' => 'integer',
    ];
}
