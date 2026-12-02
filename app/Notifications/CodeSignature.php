<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

// envoye immediatement (notifyNow, pas de file d'attente) : le locataire attend le code
// devant l'ecran, parfois a l'agence
class CodeSignature extends Notification
{
    public function __construct(
        public string $nom,
        public string $code,
        public string $document,
        public int $minutes,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Code de signature : {$this->code}")
            ->greeting('Bonjour ' . $this->nom . ',')
            ->line("Voici votre code pour signer {$this->document} :")
            ->line("# {$this->code}")
            ->line("Ce code est valable {$this->minutes} minutes et ne peut servir qu'une seule fois.")
            ->line("Saisir ce code vaut confirmation que c'est bien vous qui signez, après avoir lu le document.")
            ->line("Si vous n'êtes pas à l'origine de cette demande, ne communiquez ce code à personne et prévenez votre agence.");
    }
}
