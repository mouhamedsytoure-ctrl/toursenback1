<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

// fichier stocke en base (base64) : scan de piece d'identite, bail papier, PDF signe fige
class Document extends Model
{
    protected $fillable = ['documentable_type', 'documentable_id', 'type', 'mime', 'contenu', 'sha256', 'taille', 'ajoute_par'];

    // jamais dans une reponse JSON par accident : servi uniquement par les routes dediees
    protected $hidden = ['contenu'];

    public function documentable(): MorphTo
    {
        return $this->morphTo();
    }

    public function octets(): string
    {
        return base64_decode($this->contenu);
    }

    // "data:image/jpeg;base64,..." -> [mime, octets] ; null si le format est invalide
    public static function decoderDataUrl(string $dataUrl): ?array
    {
        if (! preg_match('#^data:([a-z]+/[a-z0-9.+-]+);base64,(.+)$#s', $dataUrl, $m)) {
            return null;
        }
        $octets = base64_decode($m[2], true);
        return $octets === false ? null : [$m[1], $octets];
    }

    public static function enregistrer(Model $parent, string $type, string $mime, string $octets, ?int $par = null): self
    {
        // un seul document de chaque type par parent : un nouveau scan remplace l'ancien
        static::where('documentable_type', $parent::class)
            ->where('documentable_id', $parent->getKey())
            ->where('type', $type)->delete();

        return static::create([
            'documentable_type' => $parent::class,
            'documentable_id'   => $parent->getKey(),
            'type'              => $type,
            'mime'              => $mime,
            'contenu'           => base64_encode($octets),
            'sha256'            => hash('sha256', $octets),
            'taille'            => strlen($octets),
            'ajoute_par'        => $par,
        ]);
    }
}
