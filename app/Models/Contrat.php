<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Contrat extends Model
{
    protected $fillable = [
        'logement_id', 'user_id',
        'preneur_nom', 'preneur_prenom', 'preneur_civilite', 'preneur_telephone', 'preneur_email',
        'preneur_adresse', 'preneur_profession', 'preneur_nationalite',
        'preneur_date_naissance', 'preneur_lieu_naissance',
        'preneur_piece_type', 'preneur_piece_numero',
        'composition', 'usage',
        'date_debut', 'date_fin', 'montant_loyer', 'caution', 'jour_echeance',
        'statut', 'est_bloque', 'motif_fin', 'archived_at', 'document',
        'signature_bailleur', 'signature_preneur', 'signe_bailleur_le', 'signe_preneur_le',
        'email_bienvenue_envoye_le', 'mot_de_passe_initial',
    ];

    // jamais renvoye dans les reponses JSON, uniquement lu en interne par le controleur
    protected $hidden = ['mot_de_passe_initial'];

    protected $appends = ['est_entierement_signe'];

    protected $casts = [
        'date_debut'                 => 'date',
        'date_fin'                   => 'date',
        'preneur_date_naissance'     => 'date',
        'archived_at'                => 'datetime',
        'montant_loyer'              => 'decimal:2',
        'caution'                    => 'decimal:2',
        'est_bloque'                 => 'boolean',
        'signe_bailleur_le'          => 'datetime',
        'signe_preneur_le'           => 'datetime',
        'email_bienvenue_envoye_le'  => 'datetime',
        // garde quelques heures/jours en attendant les signatures : chiffre (APP_KEY) pour
        // qu'un export ou une fuite de la base ne livre pas les mots de passe en clair
        'mot_de_passe_initial'       => 'encrypted',
    ];

    public function getEstEntierementSigneAttribute(): bool
    {
        return $this->signature_bailleur !== null && $this->signature_preneur !== null;
    }

    public function logement(): BelongsTo
    {
        return $this->belongsTo(Logement::class);
    }

    public function locataire(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function paiements(): HasMany
    {
        return $this->hasMany(Paiement::class);
    }

    public function medias(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable');
    }
}
