<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

// mail leger envoye des que l'agence a signe, pour un locataire absent : ses identifiants,
// pour qu'il puisse se connecter et signer depuis chez lui. Pas de PDF joint (contrat pas
// encore complet) ; le contrat signe complet suit dans BienvenueLocataire une fois qu'il a signe.
class InvitationSignatureLocataire extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $nom,
        public string $emailConnexion,
        public ?string $motDePasse,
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
            ->subject('Votre contrat SITS est prêt à signer')
            ->greeting('Bonjour ' . $this->nom . ',')
            ->line("Votre contrat de location a été préparé et signé par l'agence SITS.")
            ->line("Il ne manque plus que votre signature pour le finaliser. Connectez-vous depuis votre téléphone ou un ordinateur : le contrat s'affiche, vous le lisez, puis vous le signez à l'écran après avoir saisi un code de confirmation envoyé sur cette adresse email.")
            ->action('Me connecter et signer', $frontend)
            ->line('Vos identifiants de connexion :')
            ->line("Identifiant : **{$this->emailConnexion}**");

        if ($this->motDePasse !== null) {
            $message->line("Mot de passe provisoire : **{$this->motDePasse}**")
                ->line('Merci de changer ce mot de passe dès votre première connexion, depuis votre espace.');
        } else {
            $message->line("Mot de passe : celui qui vous a déjà été communiqué. En cas d'oubli, contactez votre agence pour le réinitialiser.");
        }

        return $message->line('Une fois signé, vous recevrez le contrat complet par email.');
    }
}
