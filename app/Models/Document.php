<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;

// fichier stocke en base (scan de piece d'identite, bail papier, PDF signe fige).
// En base plutot que sur disque : le disque Railway est efface a chaque deploiement.
// Le contenu est decoupe en morceaux (table document_morceaux) pour que chaque requete
// reste sous la limite max_allowed_packet de MySQL, quelle que soit sa configuration.
class Document extends Model
{
    public const TAILLE_MORCEAU = 512 * 1024; // caracteres base64 par morceau

    protected $fillable = ['documentable_type', 'documentable_id', 'type', 'mime', 'sha256', 'taille', 'ajoute_par'];

    public function documentable(): MorphTo
    {
        return $this->morphTo();
    }

    public function morceaux(): HasMany
    {
        return $this->hasMany(DocumentMorceau::class)->orderBy('ordre');
    }

    // contenu complet en base64 (piece jointe email, serialisable en JSON)
    public function getContenuAttribute(): string
    {
        return $this->morceaux()->pluck('contenu')->implode('');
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
        return DB::transaction(function () use ($parent, $type, $mime, $octets, $par) {
            // un seul document de chaque type par parent : un nouveau scan remplace l'ancien
            static::where('documentable_type', $parent::class)
                ->where('documentable_id', $parent->getKey())
                ->where('type', $type)->get()->each->delete();

            $doc = static::create([
                'documentable_type' => $parent::class,
                'documentable_id'   => $parent->getKey(),
                'type'              => $type,
                'mime'              => $mime,
                'sha256'            => hash('sha256', $octets),
                'taille'            => strlen($octets),
                'ajoute_par'        => $par,
            ]);

            // une requete par morceau (pas d'insert groupe : il depasserait la limite)
            foreach (str_split(base64_encode($octets), self::TAILLE_MORCEAU) as $i => $morceau) {
                DocumentMorceau::create(['document_id' => $doc->id, 'ordre' => $i, 'contenu' => $morceau]);
            }
            return $doc;
        });
    }

    protected static function booted(): void
    {
        // suppression d'un document = suppression de son contenu (meme sans cle etrangere active)
        static::deleting(fn (Document $d) => DocumentMorceau::where('document_id', $d->id)->delete());
    }
}
