<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;

// une seule ligne en base : le code requis pour les suppressions definitives
// (contrat, logement, immeuble). Seul un super admin qui connait le code actuel
// peut le changer (voir CodeSuppressionController)
class CodeSuppression extends Model
{
    protected $table = 'code_suppression';
    protected $fillable = ['code_hash', 'modifie_par'];

    public static function actuel(): ?self
    {
        return static::first();
    }

    public static function verifier(string $code): bool
    {
        $ligne = static::actuel();
        return $ligne && Hash::check($code, $ligne->code_hash);
    }

    // a appeler en tete de chaque action de suppression definitive (contrat, logement, immeuble)
    public static function verifierOuAbort(?string $code): void
    {
        abort_if(! $code || ! static::verifier($code), 403, 'Code de suppression incorrect ou manquant.');
    }

    public static function definir(string $nouveauCode, ?string $par): void
    {
        $ligne = static::actuel();
        $data = ['code_hash' => Hash::make($nouveauCode), 'modifie_par' => $par];
        if ($ligne) {
            $ligne->update($data);
        } else {
            static::create($data);
        }
    }
}
