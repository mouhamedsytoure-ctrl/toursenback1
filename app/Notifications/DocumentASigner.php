<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

// invitation (avenant) ou relance automatique : un document attend la signature du locataire
class DocumentASigner extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $nom,
        public string $document,
        public string $identifiant,
        public ?string $motDePasse = null,
        public int $relance = 0,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $frontend = rtrim(config('app.frontend_url'), '/');

        $message = (new MailMessage)
            ->subject(($this->relance > 0 ? 'Rappel : ' : '') . ucfirst($this->document) . ' en attente de votre signature — SITS')
            ->greeting('Bonjour ' . $this->nom . ',');

        if ($this->relance > 0) {
            $message->line("Votre {$this->document} a été signé par l'agence SITS, mais il attend toujours votre signature.");
        } else {
            $message->line("L'agence SITS a préparé et signé votre {$this->document}. Il ne manque plus que votre signature.");
        }

        $message->line("Connectez-vous : le document s'affiche, vous le lisez, puis vous le signez à l'écran après avoir saisi un code de confirmation envoyé sur cette adresse email.")
            ->action('Me connecter et signer', $frontend)
            ->line("Identifiant : **{$this->identifiant}**");

        if ($this->motDePasse !== null) {
            $message->line("Mot de passe provisoire : **{$this->motDePasse}**");
        } else {
            $message->line("Mot de passe : celui que vous utilisez déjà. En cas d'oubli, contactez votre agence pour le réinitialiser.");
        }

        return $message->line('Une fois signé, vous recevrez votre exemplaire complet par email.');
    }
}
