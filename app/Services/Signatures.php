<?php

namespace App\Services;

use App\Models\Avenant;
use App\Models\CodeSignature;
use App\Models\Contrat;
use App\Models\Document;
use App\Models\User;
use App\Notifications\CodeSignature as CodeSignatureMail;
use App\Support\Identite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

// Dossier de preuve d'une signature : code a usage unique envoye au locataire, trace
// (IP, appareil, compte, consentement), et PDF fige avec son certificat une fois signe.
class Signatures
{
    public const VALIDITE_MINUTES = 15;
    public const TENTATIVES_MAX = 5;
    public const CODES_PAR_HEURE = 5;

    private static function codes(Model $signable)
    {
        return CodeSignature::where('signable_type', $signable::class)->where('signable_id', $signable->getKey());
    }

    // renvoie l'adresse masquee ou le code est parti ("aw***@gmail.com")
    public static function envoyerCode(Model $signable, Contrat $contrat, string $document, ?User $par): string
    {
        $email = $contrat->preneur_email;
        abort_if(! $email, 422, "Ce locataire n'a pas d'email de contact : impossible de lui envoyer un code.");

        $dernier = self::codes($signable)->latest('id')->first();
        abort_if(
            $dernier && $dernier->created_at->gt(now()->subMinute()),
            429,
            "Un code vient d'être envoyé. Patientez une minute avant d'en demander un autre."
        );
        abort_if(
            self::codes($signable)->where('created_at', '>', now()->subHour())->count() >= self::CODES_PAR_HEURE,
            429,
            'Trop de codes demandés pour ce document. Réessayez dans une heure.'
        );

        // un seul code valable a la fois : les precedents sont perimes
        self::codes($signable)->whereNull('utilise_le')->update(['expire_le' => now()]);

        $code = (string) random_int(100000, 999999);
        $ligne = CodeSignature::create([
            'signable_type' => $signable::class,
            'signable_id'   => $signable->getKey(),
            'code_hash'     => Hash::make($code),
            'envoye_a'      => $email,
            'expire_le'     => now()->addMinutes(self::VALIDITE_MINUTES),
            'demande_par'   => $par?->id,
        ]);

        try {
            // immediat, hors file d'attente : la personne attend le code devant l'ecran
            Notification::route('mail', $email)
                ->notifyNow(new CodeSignatureMail($contrat->nomComplet(), $code, $document, self::VALIDITE_MINUTES));
        } catch (\Throwable $e) {
            $ligne->delete();
            Log::warning("Echec envoi du code de signature ({$document}) : " . $e->getMessage());
            abort(503, "Le code n'a pas pu être envoyé par email. Vérifiez l'adresse de contact ou réessayez.");
        }

        return Identite::masquerEmail($email);
    }

    // consomme le code s'il est bon ; sinon 422 avec le nombre d'essais restants
    public static function verifierCode(Model $signable, ?string $code): CodeSignature
    {
        $ligne = self::codes($signable)->whereNull('utilise_le')->latest('id')->first();
        abort_if(! $ligne || $ligne->expire_le->isPast(), 422, 'Code expiré ou inexistant. Demandez un nouveau code.');
        abort_if($ligne->tentatives >= self::TENTATIVES_MAX, 422, "Trop d'essais incorrects. Demandez un nouveau code.");

        if (! Hash::check(preg_replace('/\D+/', '', (string) $code), $ligne->code_hash)) {
            $ligne->increment('tentatives');
            $restants = self::TENTATIVES_MAX - $ligne->tentatives;
            abort(422, $restants > 0
                ? "Code incorrect. Il vous reste {$restants} essai(s)."
                : 'Code incorrect. Demandez un nouveau code.');
        }

        $ligne->update(['utilise_le' => now()]);
        return $ligne;
    }

    public static function preuve(Request $request, string $methode, ?CodeSignature $code = null, bool $consentement = false): array
    {
        $u = $request->user();
        $roles = ['super_admin' => 'super admin', 'admin' => 'agent', 'locataire' => 'locataire'];

        return array_filter([
            'methode'       => $methode,
            'horodatage'    => now()->toIso8601String(),
            'ip'            => $request->ip(),
            'appareil'      => mb_substr((string) $request->userAgent(), 0, 255) ?: null,
            'compte'        => $u ? "{$u->name} ({$u->email}, " . ($roles[$u->role] ?? $u->role) . ')' : null,
            'compte_id'     => $u?->id,
            'code_envoye_a' => $code ? Identite::masquerEmail($code->envoye_a) : null,
            'code_id'       => $code?->id,
            'consentement'  => $consentement ?: null,
        ], fn ($v) => $v !== null);
    }

    // PDF definitif : genere UNE fois a la derniere signature, puis toujours servi tel quel
    public static function figerContrat(Contrat $contrat): Document
    {
        if ($existant = $contrat->document('pdf_signe')) {
            return $existant;
        }
        $contrat->loadMissing('logement.immeuble');
        $donnees = BailPdf::donneesContrat($contrat);
        $certificat = BailPdf::certificat($donnees['reference'], $donnees, [
            BailPdf::signataire('Le bailleur', 'SITS SUARL', $contrat->signe_bailleur_le, $contrat->preuve_bailleur),
            BailPdf::signataire('Le preneur', $contrat->nomComplet(), $contrat->signe_preneur_le, $contrat->preuve_preneur),
        ]);
        return Document::enregistrer($contrat, 'pdf_signe', 'application/pdf', BailPdf::pdfContrat($contrat, false, $certificat));
    }

    public static function figerAvenant(Avenant $avenant): Document
    {
        $existant = $avenant->documents()->where('type', 'pdf_signe')->first();
        if ($existant) {
            return $existant;
        }
        $donnees = BailPdf::donneesAvenant($avenant);
        $certificat = BailPdf::certificat($donnees['reference'], $donnees, [
            BailPdf::signataire('Le bailleur', 'SITS SUARL', $avenant->signe_bailleur_le, $avenant->preuve_bailleur),
            BailPdf::signataire('Le preneur', $avenant->contrat->nomComplet(), $avenant->signe_preneur_le, $avenant->preuve_preneur),
        ]);
        return Document::enregistrer($avenant, 'pdf_signe', 'application/pdf', BailPdf::pdfAvenant($avenant, false, $certificat));
    }
}
