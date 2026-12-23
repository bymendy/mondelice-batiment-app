<?php

namespace App\Notifications;

use App\Models\Facture;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Rappel de règlement d'une facture (tâche 3.14, lot B).
 *
 * Il part à l'écran et par e-mail, uniquement vers des utilisateurs de
 * l'entreprise : l'Administratif, et la Direction au quatrième rappel. Aucun
 * message ne part vers le client : l'application rappelle, un humain agit.
 */
class RappelReglement extends Notification
{
    public const EVENEMENT = 'rappel_reglement';

    /**
     * @param Facture $facture
     * @param int $niveau Le rang du rappel, de 1 à 4.
     * @param int $jours Jours écoulés depuis l'échéance, ou depuis le dernier paiement.
     * @param float $resteDu
     */
    public function __construct(
        public readonly Facture $facture,
        public readonly int $niveau,
        public readonly int $jours,
        public readonly float $resteDu,
    ) {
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
            ->subject(sprintf('Facture %s : règlement à saisir (rappel n° %d)', $this->facture->numero, $this->niveau))
            ->greeting('Bonjour,')
            ->line($this->phrase())
            ->line('Ce rappel est envoyé automatiquement par l\'application. Aucun message n\'a été envoyé au client.')
            ->salutation(config('app.name'));
    }

    /**
     * @param object $notifiable
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'evenement' => self::EVENEMENT,
            'niveau' => $this->niveau,
            'facture_id' => $this->facture->getKey(),
            'facture_numero' => $this->facture->numero,
            'chantier_id' => $this->facture->chantier_id,
            'client' => $this->client(),
            'echeance_le' => $this->facture->echeance_le?->toDateString(),
            'reste_du' => $this->resteDu,
            'jours' => $this->jours,
            'regle' => 'facture_rappel',
            'message' => $this->phrase(),
        ];
    }

    /**
     * @return string|null
     */
    private function client(): ?string
    {
        return $this->facture->client_fige['nom'] ?? $this->facture->client?->nomAffiche();
    }

    /**
     * Phrase complète, lisible telle quelle à l'écran.
     *
     * @return string
     */
    private function phrase(): string
    {
        $montant = number_format($this->resteDu, 2, ',', ' ');
        $debut = sprintf(
            'La facture %s (%s), échue le %s, n\'est pas réglée en entier : il reste %s €.',
            $this->facture->numero,
            $this->client() ?? 'client',
            $this->facture->echeance_le?->format('d/m/Y') ?? '?',
            $montant
        );

        return $debut . ' ' . match (true) {
            $this->niveau >= 4 => 'C\'est le quatrième et dernier rappel. Saisissez le règlement s\'il est arrivé, ou décidez de la suite à donner.',
            $this->niveau === 1 => 'Si le règlement est arrivé, saisissez-le. Sinon, relancez le client.',
            default => sprintf('C\'est le rappel n° %d. Si le règlement est arrivé, saisissez-le. Sinon, relancez le client.', $this->niveau),
        };
    }
}
