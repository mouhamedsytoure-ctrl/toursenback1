<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// une seule ligne en base : la signature du bailleur (SITS SUARL), reutilisee
// automatiquement pour chaque nouveau contrat une fois enregistree
class SignatureAgence extends Model
{
    protected $table = 'signature_agence';
    protected $fillable = ['signature', 'enregistre_par'];

    public static function actuelle(): ?self
    {
        return static::first();
    }

    public static function enregistrer(string $signature, ?string $par): self
    {
        $ligne = static::first();
        if ($ligne) {
            $ligne->update(['signature' => $signature, 'enregistre_par' => $par]);
            return $ligne;
        }
        return static::create(['signature' => $signature, 'enregistre_par' => $par]);
    }
}
