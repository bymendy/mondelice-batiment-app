<?php

namespace App\Notifications;

use App\Models\Devis;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Prévient l'auteur d'un devis que le client l'a téléchargé (lot 3.7-B1).
 * Envoyée à la première consultation réelle d'un envoi seulement.
 */
class DevisConsulte extends Notification
{
    /**
     * @param Devis $devis
     * @param string $client Nom du client, tel qu'il est affiché.
     * @param string $moment Date et heure, à la seconde, dans le fuseau de l'entreprise (« 07/11/2026 à 21:57:43 »).
     */
    public function __construct(public readonly Devis $devis, public readonly string $client, public readonly string $moment)
    {
    }

    /**
     * @param object $notifiable
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    /**
     * @param object $notifiable
     * @return MailMessage
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject('Devis ' . $this->reference() . ' consulté par ' . $this->client)
            ->greeting('Bonjour,')
            ->line($this->phrase())
            ->line('Les téléchargements suivants de ce même envoi ne donneront pas de nouvel e-mail.')
            ->salutation(config('app.name'));
    }

    /**
     * Contenu de l'alerte à l'écran.
     *
     * @param object $notifiable
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'evenement' => 'devis_consulte',
            'devis_id' => $this->devis->getKey(),
            'devis_numero' => $this->devis->numero,
            'devis_titre' => $this->devis->titre,
            'client' => $this->client,
            'moment' => $this->moment,
            'message' => $this->phrase(),
        ];
    }

    /**
     * @return string
     */
    private function reference(): string
    {
        return (string) ($this->devis->numero ?? '#' . $this->devis->getKey());
    }

    /**
     * @return string
     */
    private function phrase(): string
    {
        return sprintf('Le devis %s a été consulté par %s le %s.', $this->reference(), $this->client, $this->moment);
    }
}
