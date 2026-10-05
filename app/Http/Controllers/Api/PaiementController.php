<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Paiement;
use App\Notifications\RecuDisponible;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Barryvdh\DomPDF\Facade\Pdf;

class PaiementController extends Controller
{
    public function index(Request $request)
    {
        $query = Paiement::query()->with('contrat.locataire', 'contrat.logement');

        if ($request->user()->isLocataire()) {
            $query->whereHas('contrat', fn ($q) => $q->where('user_id', $request->user()->id));
        }
        if ($request->filled('contrat_id')) {
            $query->where('contrat_id', $request->contrat_id);
        }
        if ($request->filled('statut')) {
            $query->where('statut', $request->statut);
        }

        return response()->json($query->latest()->get());
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->hasPermission('loyers', 'create'), 403);

        $data = $request->validate([
            'contrat_id'    => ['required', 'exists:contrats,id'],
            'periode'       => ['required', 'string', 'max:255'],
            'montant'       => ['required', 'numeric', 'min:0'],
            'mode_paiement' => ['required', 'in:wave,orange_money,especes'],
            'statut'        => ['nullable', 'in:paye,en_attente,retard,impaye'],
        ]);
        $statut = $data['statut'] ?? 'paye';

        // remplace un eventuel paiement annule existant plutot que de heurter
        // la contrainte unique (contrat_id, periode)
        $paiement = Paiement::updateOrCreate(
            ['contrat_id' => $data['contrat_id'], 'periode' => $data['periode']],
            [
                'montant'          => $data['montant'],
                'mode_paiement'    => $data['mode_paiement'],
                'statut'           => $statut,
                'enregistre_par'   => $request->user()->id,
                'date_paiement'    => now(),
                'motif_annulation' => null,
                'annule_par'       => null,
                'annule_le'        => null,
                'recu_envoye_at'   => null,
            ]
        );

        if ($paiement->statut === 'paye') {
            $this->envoyerNotificationRecuSiPossible($paiement);
        }

        return response()->json($paiement->fresh(), 201);
    }

    // jamais de delete : on passe en "annule" avec motif + qui/quand
    public function annuler(Request $request, Paiement $paiement)
    {
        abort_unless($request->user()->hasPermission('loyers', 'delete'), 403);

        $data = $request->validate([
            'motif' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        if ($paiement->statut === 'annule') {
            return response()->json(['message' => 'Ce paiement est déjà annulé.'], 422);
        }

        $paiement->update([
            'statut'           => 'annule',
            'motif_annulation' => $data['motif'],
            'annule_par'       => $request->user()->id,
            'annule_le'        => now(),
        ]);

        return response()->json($paiement->fresh());
    }

    public function recu(Request $request, Paiement $paiement)
    {
        $this->autoriserAccesPaiement($request, $paiement);
        $paiement->load('contrat.locataire', 'contrat.logement.immeuble');

        return response()->json([
            'agence'        => 'SITS SUARL',
            'numero'        => $paiement->recu_numero,
            'date'          => $paiement->date_paiement,
            'locataire'     => $paiement->contrat->locataire->name,
            'logement'      => $paiement->contrat->logement->immeuble->nom
                                . ' - ' . $paiement->contrat->logement->reference,
            'periode'       => $paiement->periode,
            'montant'       => $paiement->montant,
            'mode_paiement' => $paiement->mode_paiement,
            'statut'        => $paiement->statut,
        ]);
    }

    // renvoi manuel si le premier envoi a echoue ou l'email a ete corrige
    public function envoyerRecu(Request $request, Paiement $paiement)
    {
        abort_unless($request->user()->hasPermission('loyers', 'update'), 403);

        if ($paiement->statut !== 'paye') {
            return response()->json([
                'message' => "Ce paiement n'est pas encore marqué payé.",
            ], 422);
        }

        if (! $this->envoyerNotificationRecuSiPossible($paiement)) {
            return response()->json([
                'message' => "Ce locataire n'a pas d'email de contact enregistré.",
            ], 422);
        }

        return response()->json($paiement->fresh());
    }

    // envoie vers preneur_email (le vrai contact), pas l'identifiant de connexion.
    // false si pas d'email ou envoi rate ; le paiement reste enregistre dans tous les cas
    private function envoyerNotificationRecuSiPossible(Paiement $paiement): bool
    {
        $paiement->load('contrat');
        $email = $paiement->contrat?->preneur_email;

        if (! $email) {
            return false;
        }

        // PDF dans son propre try/catch : s'il echoue, l'email part quand meme sans piece jointe
        $recuPdf = null;
        try {
            $recuPdf = base64_encode(
                Pdf::loadView('paiements.quittance', $this->construireDonneesQuittance($paiement))
                    ->setPaper('a4')
                    ->output()
            );
        } catch (\Throwable $e) {
            Log::warning("Echec generation PDF du reçu pour le paiement {$paiement->id}: " . $e->getMessage());
        }

        try {
            Notification::route('mail', $email)->notify(new RecuDisponible($paiement, $recuPdf));
        } catch (\Throwable $e) {
            Log::warning("Echec envoi email de reçu pour le paiement {$paiement->id}: " . $e->getMessage());
            return false;
        }

        $paiement->recu_envoye_at = now();
        $paiement->save();

        return true;
    }

    public function quittance(Request $request, Paiement $paiement)
    {
        $this->autoriserAccesPaiement($request, $paiement);

        return Pdf::loadView('paiements.quittance', $this->construireDonneesQuittance($paiement))
            ->setPaper('a4')
            ->stream('quittance_' . $paiement->id . '.pdf');
    }

    // partage entre le telechargement et la piece jointe email
    private function construireDonneesQuittance(Paiement $paiement): array
    {
        $paiement->load('contrat.locataire', 'contrat.logement.immeuble');
        $c  = $paiement->contrat;
        $lg = $c?->logement;
        $im = $lg?->immeuble;

        $nom = $c?->locataire?->name
            ?: trim(($c->preneur_prenom ?? '') . ' ' . ($c->preneur_nom ?? ''));
        if ($nom === '') $nom = '__________';

        $adresse = trim(($im?->adresse ?: '') . ' ' . ($im?->ville ?: ''));
        if ($adresse === '') $adresse = 'Dakar';

        $dateObj = $paiement->date_paiement ?? $paiement->created_at;
        $date = $dateObj ? \Illuminate\Support\Carbon::parse($dateObj)->format('d/m/Y') : now()->format('d/m/Y');

        return [
            'logo'    => public_path('logo-toursen.jpeg'),
            'nom'     => $nom,
            'adresse' => $adresse,
            'mois'    => $this->moisFr($paiement->periode),
            'numero'  => $paiement->recu_numero ?: $paiement->id,
            'montant' => number_format((float) $paiement->montant, 0, '.', ','),
            'date'    => $date,
            'ville'   => $im?->ville ?: 'Dakar',
        ];
    }

    // bloque l'acces au recu d'un autre locataire via un id devine dans l'URL
    private function autoriserAccesPaiement(Request $request, Paiement $paiement): void
    {
        $user = $request->user();
        if ($user->isLocataire()) {
            abort_unless($paiement->contrat?->user_id === $user->id, 403);
        }
    }

    private function moisFr(?string $periode): string
    {
        if (! $periode) return '';
        $mois = ['01' => 'JANVIER', '02' => 'FEVRIER', '03' => 'MARS', '04' => 'AVRIL',
            '05' => 'MAI', '06' => 'JUIN', '07' => 'JUILLET', '08' => 'AOUT',
            '09' => 'SEPTEMBRE', '10' => 'OCTOBRE', '11' => 'NOVEMBRE', '12' => 'DECEMBRE'];
        $parts = explode('-', $periode);
        if (count($parts) === 2 && isset($mois[$parts[1]])) {
            return $mois[$parts[1]] . ' ' . $parts[0];
        }
        return strtoupper($periode);
    }
}
