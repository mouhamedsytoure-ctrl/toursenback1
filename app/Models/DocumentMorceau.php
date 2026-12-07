<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentMorceau extends Model
{
    protected $table = 'document_morceaux';
    public $timestamps = false;
    protected $fillable = ['document_id', 'ordre', 'contenu'];
}
