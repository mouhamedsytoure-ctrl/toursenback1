<?php

namespace App\Notifications;

use App\Models\Paiement;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Queue\SerializesModels;

class RecuDisponible extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    // recuPdf est attendu en base64 (pas le binaire brut) : un job ShouldQueue est
    // serialise en JSON pour aller dans la table jobs, et du binaire brut n'est pas
    // forcement de l'UTF-8 valide, ce que json_encode refuse (Malformed UTF-8 characters)
    public function __construct(public Paiement $paiement, public ?string $recuPdf = null)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $paiement = $this->paiement;
        $contrat = $paiement->contrat;
        $nom = trim(($contrat?->preneur_prenom ?? '') . ' ' . ($contrat?->preneur_nom ?? ''));
        $periodeLabel = $this->moisFr($paiement->periode);
        $montant = number_format((float) $paiement->montant, 0, '.', ' ');
        $frontend = rtrim(config('app.frontend_url'), '/');
        $lien = $frontend . '/espace?tab=paiements&paiement=' . $paiement->id;

        $message = (new MailMessage)
            ->subject('Votre reçu de loyer est disponible — SITS')
            ->greeting('Bonjour' . ($nom !== '' ? ' ' . $nom : '') . ',')
            ->line("Votre paiement de loyer pour {$periodeLabel} ({$montant} FCFA) a bien été enregistré.")
            ->line('Votre reçu est également disponible à tout moment dans votre espace locataire.')
            ->action('Voir mon reçu', $lien)
            ->line("Si le bouton ne fonctionne pas, connectez-vous simplement sur l'application et rendez-vous dans l'onglet \"Paiements\".");

        if ($this->recuPdf !== null) {
            $message->line('Vous trouverez votre reçu en pièce jointe.')
                ->attachData(base64_decode($this->recuPdf), 'recu.pdf', ['mime' => 'application/pdf']);
        }

        return $message;
    }

    private function moisFr(?string $periode): string
    {
        if (! $periode) return '';
        $mois = ['01' => 'janvier', '02' => 'février', '03' => 'mars', '04' => 'avril',
            '05' => 'mai', '06' => 'juin', '07' => 'juillet', '08' => 'août',
            '09' => 'septembre', '10' => 'octobre', '11' => 'novembre', '12' => 'décembre'];
        $parts = explode('-', $periode);
        if (count($parts) === 2 && isset($mois[$parts[1]])) {
            return $mois[$parts[1]] . ' ' . $parts[0];
        }
        return $periode;
    }
}
