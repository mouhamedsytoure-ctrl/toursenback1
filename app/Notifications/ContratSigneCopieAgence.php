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
        public string $document = 'contrat',
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(ucfirst($this->document) . ' signe — ' . $this->nomLocataire)
            ->greeting(ucfirst($this->document) . ' entierement signe')
            ->line("Le {$this->document} de {$this->nomLocataire} vient d'etre signe par les deux parties.")
            ->line('Vous trouverez ci-joint le meme exemplaire que celui envoye au locataire, avec son certificat de signature en derniere page.')
            ->attachData(base64_decode($this->contratPdf), $this->document . '.pdf', ['mime' => 'application/pdf']);
    }
}
