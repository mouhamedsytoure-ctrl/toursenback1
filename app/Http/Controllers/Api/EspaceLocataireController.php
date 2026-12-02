<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contrat;
use App\Models\Paiement;
use Illuminate\Http\Request;

class EspaceLocataireController extends Controller
{
    private function periodeCourante(): string
    {
        return now()->format('Y-m');
    }

    private function contratActif(Request $request): ?Contrat
    {
        return Contrat::where('user_id', $request->user()->id)
            ->where('statut', 'actif')
            ->with('logement.immeuble')
            ->latest()
            ->first();
    }

    public function contrat(Request $request)
    {
        $contrat = $this->contratActif($request);
        if (! $contrat) {
            return response()->json(['contrat' => null, 'paiements' => [], 'periode' => $this->periodeCourante(), 'paye_ce_mois' => false]);
        }

        $paiements = Paiement::where('contrat_id', $contrat->id)->latest()->get();
        $periode = $this->periodeCourante();
        // mois d'entree deja couvert par la caution, jamais compte impaye
        $premierMois = $contrat->date_debut?->format('Y-m') === $periode;
        $paye = $premierMois || $paiements->contains(fn ($p) => $p->periode === $periode && $p->statut === 'paye');

        // avenant signe par l'agence, en attente du locataire : bloque l'espace comme le contrat
        $avenant = $contrat->avenantEnAttente();

        return response()->json([
            'contrat'      => $contrat,
            'avenant_a_signer' => $avenant && $avenant->signature_bailleur ? $avenant : null,
            'paiements'    => $paiements,
            'periode'      => $periode,
            'paye_ce_mois' => $paye,
        ]);
    }
}
