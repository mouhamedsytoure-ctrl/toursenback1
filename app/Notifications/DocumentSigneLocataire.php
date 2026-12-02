<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

// exemplaire final signe (contrat d'un locataire deja en place, ou avenant), sans
// identifiants : ce locataire a deja recu les siens
class DocumentSigneLocataire extends Notification implements ShouldQueue
{
    use Queueable;

    // pdf en base64 : voir BienvenueLocataire (serialisation JSON de la file d'attente)
    public function __construct(
        public string $nom,
        public string $pdf,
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
            ->subject("Votre {$this->document} signé — SITS")
            ->greeting('Bonjour ' . $this->nom . ',')
            ->line("Votre {$this->document} vient d'être signé par vous et par l'agence SITS.")
            ->line('Vous trouverez ci-joint votre exemplaire, avec en dernière page le certificat de signature (dates, méthode et empreinte du document).')
            ->line('Conservez-le : il fait foi. Il reste aussi disponible à tout moment dans votre espace locataire.')
            ->attachData(base64_decode($this->pdf), $this->document . '.pdf', ['mime' => 'application/pdf']);
    }
}
