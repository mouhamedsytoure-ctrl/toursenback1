<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contrat;
use App\Models\Immeuble;
use App\Models\Logement;
use App\Models\Paiement;
use App\Models\Reclamation;
use App\Models\User;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        abort_if($request->user()->isLocataire(), 403);

        $periode = now()->format('Y-m');

        $encaisse = (float) Paiement::where('periode', $periode)
            ->where('statut', 'paye')->sum('montant');

        $contratsActifs = Contrat::where('statut', 'actif')->get(['id', 'montant_loyer', 'date_debut']);
        $attendu = (float) $contratsActifs->sum('montant_loyer');

        // pas de ligne paiement tant que rien n'est confirme, donc on compare
        // par absence de contrat_id plutot que par statut != paye (ca ne
        // trouverait jamais rien). mois d'entree exclu, deja couvert par la caution.
        $contratIdsPayes = Paiement::where('periode', $periode)
            ->where('statut', 'paye')
            ->pluck('contrat_id');
        $impayesContrats = $contratsActifs
            ->reject(fn ($c) => $c->date_debut?->format('Y-m') === $periode)
            ->whereNotIn('id', $contratIdsPayes);

        $totalLogements = Logement::count();
        $loues          = Logement::where('statut', 'loue')->count();

        return response()->json([
            'periode'            => $periode,
            'encaisse'           => $encaisse,
            'attendu'            => $attendu,
            'taux_occupation'    => $totalLogements > 0 ? round($loues / $totalLogements * 100) : 0,
            'logements_loues'    => $loues,
            'logements_total'    => $totalLogements,
            'impayes_nombre'     => $impayesContrats->count(),
            'impayes_montant'    => (float) $impayesContrats->sum('montant_loyer'),
            'reclamations_ouvertes' => Reclamation::where('statut', '!=', 'resolu')->count(),
            'nb_immeubles'       => Immeuble::count(),
            'nb_locataires'      => User::where('role', 'locataire')->count(),
        ]);
    }
}
