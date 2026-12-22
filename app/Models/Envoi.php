<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Depense / remise d'argent faite par l'agence a la demande du proprietaire
class Envoi extends Model
{
    public const CATEGORIES = [
        'remise'   => "Remise d'argent",
        'achat'    => 'Achat',
        'facture'  => 'Facture (eau, électricité, wifi…)',
        'travaux'  => 'Travaux / réparation',
        'salaire'  => 'Salaire (gardien…)',
        'autre'    => 'Autre',
    ];

    protected $fillable = ['beneficiaire', 'telephone', 'montant', 'motif', 'agent_id', 'date_envoi', 'categorie', 'immeuble_id'];
    protected $casts = ['montant' => 'float', 'date_envoi' => 'date:Y-m-d'];

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function immeuble(): BelongsTo
    {
        return $this->belongsTo(Immeuble::class);
    }
}
