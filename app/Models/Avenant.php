<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Avenant extends Model
{
    protected $fillable = [
        'contrat_id', 'type',
        'ancienne_date_fin', 'nouvelle_date_fin', 'ancien_loyer', 'nouveau_loyer', 'ancienne_caution', 'nouvelle_caution',
        'statut', 'signature_bailleur', 'signe_bailleur_le', 'preuve_bailleur',
        'signature_preneur', 'signe_preneur_le', 'preuve_preneur',
        'relances_signature', 'derniere_relance_le', 'cree_par',
    ];

    protected $appends = ['est_entierement_signe'];

    protected $casts = [
        'ancienne_date_fin'   => 'date',
        'nouvelle_date_fin'   => 'date',
        'ancien_loyer'        => 'decimal:2',
        'nouveau_loyer'       => 'decimal:2',
        'ancienne_caution'    => 'decimal:2',
        'nouvelle_caution'    => 'decimal:2',
        'signe_bailleur_le'   => 'datetime',
        'signe_preneur_le'    => 'datetime',
        'derniere_relance_le' => 'datetime',
        'preuve_bailleur'     => 'array',
        'preuve_preneur'      => 'array',
    ];

    public function getEstEntierementSigneAttribute(): bool
    {
        return $this->signature_bailleur !== null && $this->signature_preneur !== null;
    }

    public function contrat(): BelongsTo
    {
        return $this->belongsTo(Contrat::class);
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function libelle(): string
    {
        return 'avenant n°' . $this->id . ' au contrat n°' . $this->contrat_id;
    }
}
