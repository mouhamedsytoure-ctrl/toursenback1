<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Avenant;
use App\Models\SignatureAgence;
use App\Notifications\ContratSigneCopieAgence;
use App\Notifications\DocumentASigner;
use App\Notifications\DocumentSigneLocataire;
use App\Services\BailPdf;
use App\Services\Signatures;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

// Avenant (renouvellement) : meme parcours de signature que le contrat. Applique au
// contrat (date de fin, loyer, caution) uniquement une fois signe par les deux parties.
class AvenantController extends Controller
{
    private function peutGerer(Request $request, string $action): bool
    {
        return $request->user()->hasPermission('contrats', $action)
            || $request->user()->hasPermission('locataires', $action);
    }

    private function autoriserLecture(Request $request, Avenant $avenant): void
    {
        $user = $request->user();
        abort_unless($user->isPersonnel() || $avenant->contrat->user_id === $user->id, 403);
    }

    private function verifierEnAttente(Avenant $avenant): void
    {
        abort_unless($avenant->statut === 'en_attente', 422, $avenant->statut === 'signe'
            ? 'Cet avenant est déjà signé par les deux parties : il ne peut plus être modifié.'
            : 'Cet avenant a été annulé.');
    }

    // le locataire est prevenu par email des que l'agence a signe
    public static function inviterLocataire(Avenant $avenant, int $relance = 0): bool
    {
        $contrat = $avenant->contrat;
        try {
            Notification::route('mail', $contrat->preneur_email)
                ->notify(new DocumentASigner(
                    $contrat->nomComplet(),
                    "l'avenant n°{$avenant->id} à votre contrat",
                    $contrat->locataire?->email ?? '',
                    null,
                    $relance,
                ));
            return true;
        } catch (\Throwable $e) {
            Log::warning("Echec envoi invitation avenant {$avenant->id}: " . $e->getMessage());
            return false;
        }
    }

    public function texte(Request $request, Avenant $avenant)
    {
        $this->autoriserLecture($request, $avenant);
        return response()->json(['avenant_id' => $avenant->id, 'texte' => BailPdf::texteAvenant($avenant)]);
    }

    public function pdf(Request $request, Avenant $avenant)
    {
        $this->autoriserLecture($request, $avenant);
        $nom = 'avenant_' . $avenant->id;

        if ($avenant->statut === 'signe') {
            $doc = Signatures::figerAvenant($avenant);
            return response($doc->octets(), 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => 'inline; filename="' . $nom . '_signe.pdf"',
                'X-Content-SHA256'    => $doc->sha256,
                'Cache-Control'       => 'private, no-store',
            ]);
        }

        return response(BailPdf::pdfAvenant($avenant, true), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $nom . '_projet.pdf"',
            'Cache-Control'       => 'private, no-store',
        ]);
    }

    public function codeSignature(Request $request, Avenant $avenant)
    {
        $contrat = $avenant->contrat;
        $estLeLocataire = $contrat->user_id === $request->user()->id;
        abort_unless($estLeLocataire || $this->peutGerer($request, 'update'), 403);
        $this->verifierEnAttente($avenant);
        abort_if(! $avenant->signature_bailleur, 422, "L'agence n'a pas encore signé cet avenant.");

        $envoyeA = Signatures::envoyerCode($avenant, $contrat, "l'avenant n°{$avenant->id} à votre contrat", $request->user());
        return response()->json(['envoye_a' => $envoyeA, 'valable_minutes' => Signatures::VALIDITE_MINUTES]);
    }

    public function signer(Request $request, Avenant $avenant)
    {
        $data = $request->validate([
            'role'               => ['required', 'in:bailleur,preneur'],
            'signature'          => ['required', 'string', 'max:400000', 'regex:/^data:image\/png;base64,/'],
            'enregistrer_defaut' => ['nullable', 'boolean'],
            'code'               => ['nullable', 'string', 'max:10'],
            'consentement'       => ['nullable', 'boolean'],
        ], ['signature.regex' => 'La signature doit être une image PNG.']);
        $this->verifierEnAttente($avenant);
        $contrat = $avenant->contrat;

        if ($data['role'] === 'bailleur') {
            abort_unless($this->peutGerer($request, 'update'), 403);
            abort_if($avenant->signature_bailleur, 422, "L'agence a déjà signé cet avenant.");

            $avenant->update([
                'signature_bailleur' => $data['signature'],
                'signe_bailleur_le'  => now(),
                'preuve_bailleur'    => Signatures::preuve($request, 'agence'),
            ]);
            if ($request->boolean('enregistrer_defaut') && $request->user()->isSuperAdmin()) {
                SignatureAgence::enregistrer($data['signature'], $request->user()->name);
            }
            self::inviterLocataire($avenant->fresh());
        } else {
            $estLeLocataire = $contrat->user_id === $request->user()->id;
            abort_unless($estLeLocataire || $this->peutGerer($request, 'update'), 403);
            abort_if(! $avenant->signature_bailleur, 422, "L'agence n'a pas encore signé cet avenant.");
            abort_unless($request->boolean('consentement'), 422, "Le locataire doit cocher « J'ai lu l'intégralité de l'avenant et je l'accepte ».");
            abort_if(empty($data['code']), 422, 'Saisissez le code de signature reçu par email.');

            $code = Signatures::verifierCode($avenant, $data['code']);

            DB::transaction(function () use ($avenant, $contrat, $data, $request, $estLeLocataire, $code) {
                $avenant->update([
                    'signature_preneur' => $data['signature'],
                    'signe_preneur_le'  => now(),
                    'preuve_preneur'    => Signatures::preuve($request, $estLeLocataire ? 'a_distance' : 'sur_place', $code, true),
                    'statut'            => 'signe',
                ]);
                // ce n'est qu'ici, une fois les deux parties d'accord, que le contrat change
                $contrat->update([
                    'date_fin'      => $avenant->nouvelle_date_fin,
                    'montant_loyer' => $avenant->nouveau_loyer,
                    'caution'       => $avenant->nouvelle_caution,
                ]);
            });

            $this->envoyerExemplaires($avenant->fresh());
        }

        return response()->json($avenant->fresh());
    }

    private function envoyerExemplaires(Avenant $avenant): void
    {
        try {
            $pdf = Signatures::figerAvenant($avenant)->contenu;
            $nom = $avenant->contrat->nomComplet();
            Notification::route('mail', $avenant->contrat->preneur_email)
                ->notify(new DocumentSigneLocataire($nom, $pdf, 'avenant'));
            if ($agenceEmail = config('app.agence_email')) {
                Notification::route('mail', $agenceEmail)->notify(new ContratSigneCopieAgence($nom, $pdf, 'avenant'));
            }
        } catch (\Throwable $e) {
            Log::warning("Echec envoi avenant signe {$avenant->id}: " . $e->getMessage());
        }
    }

    public function envoyerInvitation(Request $request, Avenant $avenant)
    {
        abort_unless($this->peutGerer($request, 'update'), 403);
        $this->verifierEnAttente($avenant);
        abort_if(! $avenant->signature_bailleur, 422, "L'agence n'a pas encore signé cet avenant.");
        return response()->json(['email_envoye' => self::inviterLocataire($avenant)]);
    }

    public function annuler(Request $request, Avenant $avenant)
    {
        abort_unless($this->peutGerer($request, 'update'), 403);
        $this->verifierEnAttente($avenant);
        $avenant->update(['statut' => 'annule']);
        return response()->json($avenant->fresh());
    }
}
