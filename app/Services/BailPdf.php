<?php

namespace App\Services;

use App\Models\Avenant;
use App\Models\Contrat;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;

// Tout ce qui fabrique le texte et les PDF d'un bail ou d'un avenant, partage entre
// l'affichage, le telechargement, la piece jointe email et le PDF signe fige.
class BailPdf
{
    public const PIECES = [
        'cni'          => "carte nationale d'identité",
        'passeport'    => 'passeport',
        'permis'       => 'permis de conduire',
        'carte_sejour' => 'carte de séjour',
        'autre'        => "pièce d'identité",
    ];

    // suppose logement.immeuble deja charge
    public static function donneesContrat(Contrat $contrat): array
    {
        $l  = $contrat->logement;
        $im = $l?->immeuble;

        $nom = $contrat->nomComplet();
        if ($nom === '') $nom = '__________';
        $loyer   = (int) round($contrat->montant_loyer);
        $caution = (int) round($contrat->caution);

        return [
            'logo'              => public_path('logo-toursen.jpeg'),
            'civ'               => $contrat->preneur_civilite ?: 'Monsieur/Madame',
            'nom'               => $nom,
            'identite'          => self::identite($contrat),
            'villeImm'          => $im?->ville ?: 'Dakar',
            'adresseImm'        => $im?->adresse ?: ($im?->nom ?? '__________'),
            'etage'             => self::labelEtage($l?->etage ?? 0),
            'typeLog'           => $l?->type ? str_replace('_', ' ', $l->type) : 'logement',
            'usage'             => $contrat->usage ?: 'domestique',
            'compo'             => $contrat->composition ?: '__________',
            'loyer'             => $loyer,
            'loyerLettres'      => self::enLettres($loyer),
            'jourTxt'           => str_pad((string) (int) ($contrat->jour_echeance ?? 5), 2, '0', STR_PAD_LEFT),
            'debut'             => self::date($contrat->date_debut),
            'fin'               => self::date($contrat->date_fin),
            'caution'           => $caution,
            'cautionLettres'    => self::enLettres($caution),
            'moisCaution'       => $loyer > 0 ? max(1, (int) round($caution / $loyer)) : 2,
            'nbMois'            => ($contrat->date_debut && $contrat->date_fin) ? max(1, $contrat->date_debut->diffInMonths($contrat->date_fin)) : 12,
            'signatureBailleur' => $contrat->signature_bailleur,
            'signaturePreneur'  => $contrat->signature_preneur,
            'reference'         => 'Contrat n°' . $contrat->id,
        ];
    }

    // "ne(e) le 12 mars 1990 a Thies, de nationalite senegalaise, profession ..., titulaire
    // de la carte nationale d'identite n° ..., valable jusqu'au ..., demeurant ..., tel ..."
    public static function identite(Contrat $c): string
    {
        $morceaux = [];
        if ($c->preneur_date_naissance) {
            $morceaux[] = 'né(e) le ' . self::date($c->preneur_date_naissance)
                . ($c->preneur_lieu_naissance ? ' à ' . $c->preneur_lieu_naissance : '');
        }
        if ($c->preneur_nationalite) $morceaux[] = 'de nationalité ' . mb_strtolower($c->preneur_nationalite);
        if ($c->preneur_profession) $morceaux[] = 'profession : ' . $c->preneur_profession;
        if ($c->preneur_piece_numero) {
            $morceaux[] = 'titulaire de la ' . (self::PIECES[$c->preneur_piece_type] ?? "pièce d'identité")
                . ' n° ' . $c->preneur_piece_numero
                . ($c->preneur_piece_expiration ? ", valable jusqu'au " . self::date($c->preneur_piece_expiration) : '');
        }
        if ($c->preneur_adresse) $morceaux[] = 'demeurant ' . $c->preneur_adresse;
        if ($c->preneur_telephone) $morceaux[] = 'téléphone ' . $c->preneur_telephone;
        if ($c->preneur_email) $morceaux[] = 'email ' . $c->preneur_email;
        return implode(', ', $morceaux);
    }

    public static function pdfContrat(Contrat $contrat, bool $projet, ?array $certificat = null): string
    {
        $contrat->loadMissing('logement.immeuble');
        $donnees = self::donneesContrat($contrat) + ['projet' => $projet, 'certificat' => $certificat];
        return self::rendre('contrats.bail', $donnees);
    }

    // polices integrees en partie seulement (caracteres utilises) : PDF ~10x plus leger,
    // ce qui compte pour le stockage en base et les pieces jointes email
    private static function rendre(string $vue, array $donnees): string
    {
        return Pdf::loadView($vue, $donnees)->setPaper('a4')
            ->setOption('isFontSubsettingEnabled', true)->output();
    }

    public static function donneesAvenant(Avenant $avenant): array
    {
        $contrat = $avenant->contrat;
        $contrat->loadMissing('logement.immeuble');
        $base = self::donneesContrat($contrat);
        $nouveauLoyer = (int) round($avenant->nouveau_loyer);
        $nouvelleCaution = (int) round($avenant->nouvelle_caution);

        return [
            'logo'                   => $base['logo'],
            'civ'                    => $base['civ'],
            'nom'                    => $base['nom'],
            'identite'               => $base['identite'],
            'numero'                 => $avenant->id,
            'contratId'              => $contrat->id,
            'contratDebut'           => $base['debut'],
            'logementTxt'            => $base['typeLog'] . ' situé au ' . $base['etage'] . ', ' . $base['adresseImm'] . ', ' . $base['villeImm'],
            'ancienneFin'            => self::date($avenant->ancienne_date_fin),
            'nouvelleFin'            => self::date($avenant->nouvelle_date_fin),
            'loyerChange'            => (int) round($avenant->ancien_loyer) !== $nouveauLoyer,
            'ancienLoyer'            => (int) round($avenant->ancien_loyer),
            'nouveauLoyer'           => $nouveauLoyer,
            'nouveauLoyerLettres'    => self::enLettres($nouveauLoyer),
            'cautionChange'          => (int) round($avenant->ancienne_caution) !== $nouvelleCaution,
            'ancienneCaution'        => (int) round($avenant->ancienne_caution),
            'nouvelleCaution'        => $nouvelleCaution,
            'nouvelleCautionLettres' => self::enLettres($nouvelleCaution),
            'villeImm'               => $base['villeImm'],
            'dateAvenant'            => self::date($avenant->created_at),
            'signatureBailleur'      => $avenant->signature_bailleur,
            'signaturePreneur'       => $avenant->signature_preneur,
            'reference'              => 'Avenant n°' . $avenant->id . ' au contrat n°' . $contrat->id,
        ];
    }

    public static function pdfAvenant(Avenant $avenant, bool $projet, ?array $certificat = null): string
    {
        $donnees = self::donneesAvenant($avenant) + ['projet' => $projet, 'certificat' => $certificat];
        return self::rendre('contrats.avenant', $donnees);
    }

    private static function fcfa(int $n): string
    {
        return number_format($n, 0, ',', ' ') . ' FCFA';
    }

    // texte lu par le locataire AVANT de signer un avenant (meme contenu que le PDF)
    public static function texteAvenant(Avenant $avenant): string
    {
        $d = self::donneesAvenant($avenant);
        $lignes = [
            'SITS SUARL',
            'Rue 13x12 Médina, Dakar, Sénégal',
            '',
            "AVENANT N°{$d['numero']} AU CONTRAT DE LOCATION N°{$d['contratId']}",
            '',
            'ENTRE LES SOUSSIGNÉS :',
            'SITS SUARL, représenté par Daouda Sikhou TIMERA, ci-après dénommé le bailleur,',
            "ET {$d['civ']} {$d['nom']}" . ($d['identite'] ? ", {$d['identite']}" : '') . ', ci-après dénommé le preneur,',
            '',
            "Il est rappelé que les parties sont liées par le contrat de location n°{$d['contratId']} ayant pris effet le {$d['contratDebut']}, portant sur un {$d['logementTxt']}.",
            '',
            'IL A ÉTÉ CONVENU CE QUI SUIT :',
            '',
            "Article 1 — Durée : le bail est prolongé. Sa date de fin, initialement fixée au {$d['ancienneFin']}, est portée au {$d['nouvelleFin']}.",
        ];
        $n = 2;
        if ($d['loyerChange']) {
            $lignes[] = "Article {$n} — Loyer : à compter de la prise d'effet du présent avenant, le loyer mensuel passe de " . self::fcfa($d['ancienLoyer']) . " à {$d['nouveauLoyerLettres']} francs (" . self::fcfa($d['nouveauLoyer']) . ').';
            $n++;
        }
        if ($d['cautionChange']) {
            $lignes[] = "Article {$n} — Garantie : le montant de la caution passe de " . self::fcfa($d['ancienneCaution']) . " à {$d['nouvelleCautionLettres']} francs (" . self::fcfa($d['nouvelleCaution']) . ').';
            $n++;
        }
        $lignes[] = "Article {$n} — Toutes les autres clauses et conditions du contrat de location demeurent inchangées.";
        $lignes[] = '';
        $lignes[] = "Fait à {$d['villeImm']}, le {$d['dateAvenant']}.";
        return implode("\n", $lignes);
    }

    // page finale du PDF signe : qui a signe, quand, comment, et l'empreinte du contenu
    public static function certificat(string $reference, array $donnees, array $signataires): array
    {
        // empreinte du contenu contractuel (valeurs + images de signature) : permet de
        // prouver plus tard que le contenu n'a pas ete modifie apres la signature
        $contenu = $donnees;
        unset($contenu['logo'], $contenu['projet'], $contenu['certificat']);
        foreach (['signatureBailleur', 'signaturePreneur'] as $k) {
            if (! empty($contenu[$k])) $contenu[$k] = hash('sha256', $contenu[$k]);
        }
        ksort($contenu);

        return [
            'reference'   => $reference,
            'fige_le'     => self::dateHeure(now()),
            'empreinte'   => hash('sha256', json_encode($contenu, JSON_UNESCAPED_UNICODE)),
            'signataires' => $signataires,
        ];
    }

    // une ligne du certificat, a partir de la preuve enregistree au moment de la signature
    public static function signataire(string $role, string $nom, $signeLe, ?array $preuve): array
    {
        $preuve = $preuve ?? [];
        $methodes = [
            'a_distance'           => 'À distance, depuis son espace personnel',
            'sur_place'            => "Sur place, sur l'appareil de l'agence",
            'agence'               => "Par un membre habilité de l'agence",
            'signature_par_defaut' => "Signature enregistrée de l'agence, apposée automatiquement",
            'anterieure'           => 'Signature antérieure à la mise en place du dossier de preuve',
        ];
        $methode = $preuve['methode'] ?? 'anterieure';

        return [
            'role'         => $role,
            'nom'          => $nom,
            'date'         => $signeLe ? self::dateHeure($signeLe) : '—',
            'methode'      => $methodes[$methode] ?? $methode,
            'code'         => isset($preuve['code_envoye_a']) ? 'Code à usage unique envoyé à ' . $preuve['code_envoye_a'] . ', saisi correctement' : null,
            'consentement' => ! empty($preuve['consentement']) ? "A coché « J'ai lu l'intégralité du document et je l'accepte »" : null,
            'compte'       => $preuve['compte'] ?? null,
            'ip'           => $preuve['ip'] ?? null,
            'appareil'     => isset($preuve['appareil']) ? mb_substr($preuve['appareil'], 0, 140) : null,
        ];
    }

    public static function date($d): string
    {
        return $d ? Carbon::parse($d)->locale('fr')->translatedFormat('d F Y') : '__________';
    }

    public static function dateHeure($d): string
    {
        return Carbon::parse($d)->timezone('Africa/Dakar')->locale('fr')->translatedFormat('d F Y à H:i:s') . ' (heure de Dakar)';
    }

    public static function labelEtage(int $e): string
    {
        if ($e === 0) return 'rez-de-chaussee';
        if ($e === 1) return '1er etage';
        return $e . 'e etage';
    }

    // Nombre entier -> lettres (francais), pour les montants
    public static function enLettres(int $n): string
    {
        if ($n === 0) return 'zero';
        $unites = ['', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf',
            'dix', 'onze', 'douze', 'treize', 'quatorze', 'quinze', 'seize', 'dix-sept', 'dix-huit', 'dix-neuf'];
        $dizaines = ['', '', 'vingt', 'trente', 'quarante', 'cinquante', 'soixante', 'soixante', 'quatre-vingt', 'quatre-vingt'];

        $convertirCent = function (int $c) use (&$convertirCent, $unites, $dizaines): string {
            if ($c < 20) return $unites[$c];
            if ($c < 100) {
                $d = intdiv($c, 10); $u = $c % 10;
                if ($d === 7 || $d === 9) {
                    $base = $dizaines[$d];
                    $reste = 10 + $u;
                    return trim($base . '-' . $unites[$reste]);
                }
                $mot = $dizaines[$d];
                if ($u === 1 && $d !== 8) return $mot . ' et un';
                if ($u === 0) return ($d === 8) ? $mot . 's' : $mot;
                return $mot . '-' . $unites[$u];
            }
            $cent = intdiv($c, 100); $reste = $c % 100;
            $prefix = ($cent === 1) ? 'cent' : $unites[$cent] . ' cent';
            if ($reste === 0) return ($cent > 1) ? $prefix . 's' : $prefix;
            return $prefix . ' ' . $convertirCent($reste);
        };

        $parts = [];
        $millions = intdiv($n, 1000000); $n %= 1000000;
        $milliers = intdiv($n, 1000);     $n %= 1000;
        $reste    = $n;

        if ($millions > 0) {
            $parts[] = ($millions === 1 ? 'un million' : $convertirCent($millions) . ' millions');
        }
        if ($milliers > 0) {
            $parts[] = ($milliers === 1 ? 'mille' : $convertirCent($milliers) . ' mille');
        }
        if ($reste > 0) {
            $parts[] = $convertirCent($reste);
        }
        return ucfirst(implode(' ', $parts));
    }
}
