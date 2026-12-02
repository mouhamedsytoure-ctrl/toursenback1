<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\AvenantController;
use App\Models\Avenant;
use App\Models\Contrat;
use App\Notifications\DocumentASigner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

// Relance par email les locataires dont le contrat (ou l'avenant) attend leur signature :
// 3 jours apres la signature de l'agence, puis tous les 4 jours, 3 relances au maximum.
// Lancee chaque jour par le planificateur (routes/console.php, schedule:work dans start.sh).
class RelancerSignatures extends Command
{
    protected $signature = 'signatures:relancer';
    protected $description = 'Relance les locataires qui doivent encore signer leur contrat ou leur avenant';

    public const MAX_RELANCES = 3;

    private function aRelancer($q)
    {
        return $q->where('relances_signature', '<', self::MAX_RELANCES)
            ->where(function ($q) {
                $q->where(fn ($q) => $q->whereNull('derniere_relance_le')->where('signe_bailleur_le', '<=', now()->subDays(3)))
                  ->orWhere('derniere_relance_le', '<=', now()->subDays(4));
            });
    }

    public function handle(): int
    {
        $n = 0;

        $contrats = $this->aRelancer(
            Contrat::where('statut', 'actif')->whereNull('archived_at')
                ->where('mode_signature', 'electronique')
                ->whereNotNull('signature_bailleur')->whereNull('signature_preneur')
                ->where('est_bloque', false)
        )->get();

        foreach ($contrats as $contrat) {
            try {
                Notification::route('mail', $contrat->preneur_email)->notify(new DocumentASigner(
                    $contrat->nomComplet(),
                    'contrat de location',
                    $contrat->locataire?->email ?? '',
                    $contrat->mot_de_passe_initial,
                    $contrat->relances_signature + 1,
                ));
                $contrat->update(['relances_signature' => $contrat->relances_signature + 1, 'derniere_relance_le' => now()]);
                $n++;
            } catch (\Throwable $e) {
                Log::warning("Relance signature contrat {$contrat->id} : " . $e->getMessage());
            }
        }

        $avenants = $this->aRelancer(
            Avenant::where('statut', 'en_attente')->whereNotNull('signature_bailleur')->whereNull('signature_preneur')
        )->get();

        foreach ($avenants as $avenant) {
            if (AvenantController::inviterLocataire($avenant, $avenant->relances_signature + 1)) {
                $avenant->update(['relances_signature' => $avenant->relances_signature + 1, 'derniere_relance_le' => now()]);
                $n++;
            }
        }

        $this->info("{$n} relance(s) envoyée(s).");
        return self::SUCCESS;
    }
}
