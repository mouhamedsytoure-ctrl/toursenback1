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
        'statut', 'est_bloque', 'motif_fin', 'date_depart', 'caution_restituee', 'commentaire_depart', 'depart_enregistre_par', 'archived_at', 'document',
        'signature_bailleur', 'signature_preneur', 'signe_bailleur_le', 'signe_preneur_le',
        'email_bienvenue_envoye_le', 'mot_de_passe_initial', 'email_invitation_envoye_le',
        'preneur_telephone_norm', 'preneur_piece_norm', 'preneur_piece_expiration',
        'deja_en_place', 'mode_signature', 'preuve_bailleur', 'preuve_preneur',
        'relances_signature', 'derniere_relance_le',
    ];

    // jamais renvoye dans les reponses JSON, uniquement lu en interne par le controleur
    protected $hidden = ['mot_de_passe_initial'];

    protected $appends = ['est_entierement_signe', 'signature_preneur_attendue'];

    protected $casts = [
        'date_debut'                 => 'date',
        'date_fin'                   => 'date',
        'date_depart'                => 'date',
        'caution_restituee'          => 'decimal:2',
        'preneur_date_naissance'     => 'date',
        'archived_at'                => 'datetime',
        'montant_loyer'              => 'decimal:2',
        'caution'                    => 'decimal:2',
        'est_bloque'                 => 'boolean',
        'signe_bailleur_le'          => 'datetime',
        'signe_preneur_le'           => 'datetime',
        'email_bienvenue_envoye_le'  => 'datetime',
        'email_invitation_envoye_le' => 'datetime',
        'preneur_piece_expiration'   => 'date',
        'deja_en_place'              => 'boolean',
        'preuve_bailleur'            => 'array',
        'preuve_preneur'             => 'array',
        'derniere_relance_le'        => 'datetime',
        // garde quelques heures/jours en attendant les signatures : chiffre (APP_KEY) pour
        // qu'un export ou une fuite de la base ne livre pas les mots de passe en clair
        'mot_de_passe_initial'       => 'encrypted',
    ];

    // un bail papier scanne vaut signature : le locataire l'a deja signe a la main
    public function getEstEntierementSigneAttribute(): bool
    {
        if ($this->mode_signature === 'papier') {
            return true;
        }
        return $this->signature_bailleur !== null && $this->signature_preneur !== null;
    }

    // l'agence a signe, il ne manque que le locataire : son espace est bloque tant qu'il
    // n'a pas lu et signe
    public function getSignaturePreneurAttendueAttribute(): bool
    {
        return $this->mode_signature !== 'papier'
            && $this->signature_bailleur !== null
            && $this->signature_preneur === null;
    }

    public function nomComplet(): string
    {
        return trim(($this->preneur_prenom ?? '') . ' ' . ($this->preneur_nom ?? ''));
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function document(string $type): ?Document
    {
        return $this->documents()->where('type', $type)->latest('id')->first();
    }

    public function avenants(): HasMany
    {
        return $this->hasMany(Avenant::class)->latest('id');
    }

    public function avenantEnAttente(): ?Avenant
    {
        return $this->hasMany(Avenant::class)->where('statut', 'en_attente')->latest('id')->first();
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
