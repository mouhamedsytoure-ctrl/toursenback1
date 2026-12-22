<?php

namespace App\Services;

use App\Models\Contrat;
use App\Models\Immeuble;
use App\Models\Paiement;
use Carbon\Carbon;

// Rapport mensuel des loyers : qui a paye, qui a paye en partie, qui doit encore,
// par immeuble et au total. Sert a l'ecran "Rapports", au PDF et a l'export Excel.
class RapportLoyers
{
    public const MOIS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    public const MOIS_COURTS = ['Janv.', 'Févr.', 'Mars', 'Avr.', 'Mai', 'Juin', 'Juil.', 'Août', 'Sept.', 'Oct.', 'Nov.', 'Déc.'];

    public const TYPES = [
        'appartement' => 'Appartement', 'studio' => 'Studio',
        'mini_studio' => 'Mini studio', 'local_commercial' => 'Local commercial',
    ];

    public static function libellePeriode(string $periode): string
    {
        [$a, $m] = explode('-', $periode);
        return ucfirst(self::MOIS[(int) $m - 1]) . ' ' . $a;
    }

    public static function libelleEtage(int $etage): string
    {
        return $etage === 0 ? 'RDC' : ($etage === 1 ? '1er' : $etage . 'e');
    }

    public function generer(string $periode, ?int $immeubleId = null, bool $demo = false): array
    {
        $debut = Carbon::createFromFormat('Y-m-d', $periode . '-01')->startOfDay();
        $fin = $debut->copy()->endOfMonth();

        $immeubles = Immeuble::with(['logements' => fn ($q) => $q->orderBy('etage')->orderBy('reference')])
            ->when($immeubleId, fn ($q) => $q->where('id', $immeubleId))
            ->orderBy('nom')->get();
        $logementIds = $immeubles->flatMap->logements->pluck('id');

        $paiements = Paiement::where('periode', $periode)
            ->where('statut', '!=', 'annule')
            ->whereHas('contrat', fn ($q) => $q->whereIn('logement_id', $logementIds))
            ->get()->groupBy('contrat_id');

        // contrats en cours ce mois-ci, plus ceux qui ont un paiement sur la periode
        // (un locataire parti depuis doit quand meme apparaitre dans un ancien rapport)
        $contrats = Contrat::whereIn('logement_id', $logementIds)
            ->where(function ($q) use ($paiements) {
                $q->whereIn('statut', ['actif', 'a_renouveler'])->orWhereIn('id', $paiements->keys());
            })
            ->where(fn ($q) => $q->whereNull('date_debut')->orWhereDate('date_debut', '<=', $fin))
            ->orderBy('id')->get()->groupBy('logement_id');

        $blocs = [];
        foreach ($immeubles as $immeuble) {
            $lignes = [];
            foreach ($immeuble->logements as $logement) {
                $base = [
                    'logement_id' => $logement->id,
                    'etage'       => self::libelleEtage((int) $logement->etage),
                    'etage_num'   => (int) $logement->etage,
                    'reference'   => $logement->reference,
                    'type'        => self::TYPES[$logement->type] ?? $logement->type,
                ];
                if ($demo) {
                    if ($logement->statut !== 'indisponible') $lignes[] = $base + $this->ligneDemo($logement, $periode);
                    continue;
                }
                $liste = $contrats->get($logement->id, collect());
                if ($liste->isEmpty()) {
                    if ($logement->statut === 'indisponible') continue;
                    $lignes[] = $base + [
                        'contrat_id' => null, 'locataire' => null, 'telephone' => null,
                        'loyer' => (float) $logement->loyer, 'paye' => 0.0, 'reste' => 0.0,
                        // loue sans contrat = locataire en place pas encore saisi dans l'appli
                        'statut' => $logement->statut === 'loue' ? 'sans_contrat' : 'vacant',
                        'mode' => null, 'date_paiement' => null,
                    ];
                    continue;
                }
                foreach ($liste as $contrat) {
                    $ps = $paiements->get($contrat->id, collect());
                    $paye = (float) $ps->where('statut', 'paye')->sum('montant');
                    $loyer = (float) $contrat->montant_loyer;
                    $entree = $contrat->date_debut?->format('Y-m') === $periode;
                    $statut = $paye >= $loyer && $loyer > 0 ? 'paye'
                        : ($paye > 0 ? 'partiel' : ($entree ? 'entree' : 'impaye'));
                    $dernier = $ps->where('statut', 'paye')->sortByDesc('date_paiement')->first();
                    $lignes[] = $base + [
                        'contrat_id'    => $contrat->id,
                        'locataire'     => trim($contrat->preneur_prenom . ' ' . $contrat->preneur_nom),
                        'telephone'     => $contrat->preneur_telephone,
                        'loyer'         => $loyer,
                        'paye'          => $paye,
                        // mois d'entree : couvert par la caution versee a la signature
                        'reste'         => $statut === 'entree' ? 0.0 : max(0.0, $loyer - $paye),
                        'statut'        => $statut,
                        'mode'          => $dernier?->mode_paiement,
                        'date_paiement' => $dernier?->date_paiement?->format('Y-m-d'),
                    ];
                }
            }
            $blocs[] = [
                'id' => $immeuble->id, 'nom' => $immeuble->nom, 'adresse' => $immeuble->adresse,
                'stats' => $this->stats($lignes, $immeuble->logements->count()),
                'lignes' => $lignes,
            ];
        }

        $toutes = collect($blocs)->flatMap(fn ($b) => $b['lignes'])->all();
        return [
            'periode'  => $periode,
            'libelle'  => self::libellePeriode($periode),
            'genere_le' => now()->timezone('Africa/Dakar')->format('d/m/Y à H:i'),
            'total'    => $this->stats($toutes, $immeubles->sum(fn ($i) => $i->logements->count())),
            'immeubles' => $blocs,
            'annee'    => $demo ? $this->anneeDemo($periode, $toutes) : $this->annee((int) substr($periode, 0, 4), $logementIds->all()),
            'demo'     => $demo,
        ];
    }

    private function stats(array $lignes, int $nbLogements): array
    {
        $c = collect($lignes);
        $suivis = $c->whereIn('statut', ['paye', 'partiel', 'impaye']);
        $attendu = (float) $suivis->sum('loyer');
        $encaisse = (float) $c->sum('paye');
        $compte = fn ($s) => $c->where('statut', $s)->count();
        return [
            'logements'    => $nbLogements,
            'locataires'   => $c->whereNotNull('contrat_id')->count(),
            'attendu'      => $attendu,
            'encaisse'     => $encaisse,
            'reste'        => (float) $c->sum('reste'),
            'taux'         => $attendu > 0 ? round(min(100, $encaisse / $attendu * 100), 1) : 0,
            'nb_paye'      => $compte('paye'),
            'nb_partiel'   => $compte('partiel'),
            'nb_impaye'    => $compte('impaye'),
            'nb_entree'    => $compte('entree'),
            'nb_sans_contrat' => $compte('sans_contrat'),
            'nb_vacant'    => $compte('vacant'),
            'loyer_sans_contrat' => (float) $c->where('statut', 'sans_contrat')->sum('loyer'),
        ];
    }

    // ---- mode exemple : vrais logements, locataires et paiements FICTIFS, rien n'est lu
    // ni ecrit dans les contrats / paiements. Tirage stable (meme mois = meme resultat).
    private const PRENOMS = ['Awa', 'Moussa', 'Fatou', 'Ibrahima', 'Khady', 'Omar', 'Aminata', 'Cheikh', 'Mariama', 'Abdou', 'Coumba', 'Pape', 'Ndeye', 'Lamine', 'Aissatou', 'Modou'];
    private const NOMS = ['Diop', 'Fall', 'Ndiaye', 'Sarr', 'Ba', 'Sy', 'Kane', 'Gueye', 'Diallo', 'Faye', 'Sow', 'Cisse', 'Mbaye', 'Thiam', 'Seck', 'Camara'];

    private function ligneDemo(\App\Models\Logement $logement, string $periode): array
    {
        $h = crc32($periode . '-' . $logement->id);
        $loyer = (float) $logement->loyer ?: 150000.0;
        $tirage = $h % 100;
        $statut = $tirage < 68 ? 'paye' : ($tirage < 80 ? 'partiel' : ($tirage < 96 ? 'impaye' : 'entree'));
        $paye = $statut === 'paye' ? $loyer : ($statut === 'partiel' ? round($loyer * (0.3 + ($h % 5) / 10), -3) : 0.0);
        $jour = 1 + ($h % 12);
        return [
            'contrat_id'    => -$logement->id,
            'locataire'     => self::PRENOMS[$h % 16] . ' ' . self::NOMS[intdiv($h, 16) % 16] . ' (exemple)',
            'telephone'     => '77 000 ' . str_pad((string) ($h % 100), 2, '0', STR_PAD_LEFT) . ' ' . str_pad((string) (intdiv($h, 100) % 100), 2, '0', STR_PAD_LEFT),
            'loyer'         => $loyer,
            'paye'          => $paye,
            'reste'         => $statut === 'entree' ? 0.0 : max(0.0, $loyer - $paye),
            'statut'        => $statut,
            'mode'          => $paye > 0 ? ['wave', 'orange_money', 'especes'][$h % 3] : null,
            'date_paiement' => $paye > 0 ? $periode . '-' . str_pad((string) $jour, 2, '0', STR_PAD_LEFT) : null,
        ];
    }

    private function anneeDemo(string $periode, array $lignes): array
    {
        [$an, $mois] = array_map('intval', explode('-', $periode));
        $base = (float) collect($lignes)->sum('loyer');
        $res = [];
        for ($m = 1; $m <= 12; $m++) {
            $p = sprintf('%d-%02d', $an, $m);
            $v = $m === $mois ? (float) collect($lignes)->sum('paye') : ($m < $mois ? round($base * (0.72 + (crc32($p) % 20) / 100), -3) : 0.0);
            $res[] = ['periode' => $p, 'mois' => self::MOIS_COURTS[$m - 1], 'encaisse' => $v];
        }
        return $res;
    }

    // encaisse mois par mois sur l'annee, pour le graphique
    private function annee(int $an, array $logementIds): array
    {
        $parMois = Paiement::where('periode', 'like', $an . '-%')->where('statut', 'paye')
            ->whereHas('contrat', fn ($q) => $q->whereIn('logement_id', $logementIds))
            ->selectRaw('periode, SUM(montant) as total')->groupBy('periode')->pluck('total', 'periode');
        $res = [];
        for ($m = 1; $m <= 12; $m++) {
            $p = sprintf('%d-%02d', $an, $m);
            $res[] = ['periode' => $p, 'mois' => self::MOIS_COURTS[$m - 1], 'encaisse' => (float) ($parMois[$p] ?? 0)];
        }
        return $res;
    }
}
