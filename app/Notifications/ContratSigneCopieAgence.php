<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

// copie du contrat entierement signe pour l'agence elle-meme (meme PDF que celui recu
// par le locataire), pour archive, envoyee au moment ou la signature du preneur complete le contrat
class ContratSigneCopieAgence extends Notification implements ShouldQueue
{
    use Queueable;

    // contratPdf est attendu en base64 (pas le binaire brut), voir BienvenueLocataire
    public function __construct(
        public string $nomLocataire,
        public string $contratPdf,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Contrat signe — ' . $this->nomLocataire)
            ->greeting('Contrat entierement signe')
            ->line("Le contrat de {$this->nomLocataire} vient d'etre signe par les deux parties.")
            ->line('Vous trouverez ci-joint le meme exemplaire que celui envoye au locataire.')
            ->attachData(base64_decode($this->contratPdf), 'contrat.pdf', ['mime' => 'application/pdf']);
    }
}
