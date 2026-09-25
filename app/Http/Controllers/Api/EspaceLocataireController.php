<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contrat;
use App\Models\Paiement;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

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

        return response()->json([
            'contrat'      => $contrat,
            'paiements'    => $paiements,
            'periode'      => $periode,
            'paye_ce_mois' => $paye,
        ]);
    }

    // simulation : passe direct a "paye", pas de vraie integration Wave/OM branchee
    public function payer(Request $request)
    {
        $data = $request->validate([
            'mode_paiement' => ['required', 'in:wave,orange_money,especes'],
            'periode'       => ['nullable', 'string', 'max:255'],
        ]);

        $contrat = $this->contratActif($request);
        if (! $contrat) {
            return response()->json(['message' => "Aucun contrat actif pour ce compte."], 404);
        }

        $periode = $data['periode'] ?? $this->periodeCourante();

        $dejaPaye = Paiement::where('contrat_id', $contrat->id)
            ->where('periode', $periode)
            ->where('statut', 'paye')
            ->exists();
        if ($dejaPaye) {
            return response()->json(['message' => "Le loyer de $periode est deja paye."], 409);
        }

        $paiement = Paiement::create([
            'contrat_id'            => $contrat->id,
            'periode'               => $periode,
            'montant'               => $contrat->montant_loyer,
            'mode_paiement'         => $data['mode_paiement'],
            'statut'                => 'paye', // simule : automatique
            'reference_transaction' => 'SIM-' . strtoupper(Str::random(10)),
            'enregistre_par'        => $request->user()->id,
        ]);

        return response()->json([
            'message'  => 'Paiement effectue.',
            'paiement' => $paiement->fresh(),
        ], 201);
    }
}
