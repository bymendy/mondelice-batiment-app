<?php

namespace App\Notifications;

use App\Models\Chantier;
use App\Services\Factures\AlertesRetenue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Alerte interne de la retenue de garantie (tâche 3.15, lot A) : un préavis
 * trente jours avant la libération, puis une alerte quand la retenue est libérée.
 *
 * Elle part à l'écran et par e-mail, uniquement vers l'Administratif et la
 * Direction de l'entreprise. Aucun message ne part vers le client :
 * l'application prévient, un humain réclame la somme.
 */
class AlerteRetenue extends Notification
{
    public const EVENEMENT = 'retenue_alerte';

    /**
     * @param Chantier $chantier
     * @param string $type preavis ou liberee.
     * @param string $date AAAA-MM-JJ : le jour de la libération, prévue ou faite.
     * @param float $montant Ce qui reste retenu sur le chantier.
     */
    public function __construct(
        public readonly Chantier $chantier,
        public readonly string $type,
        public readonly string $date,
        public readonly float $montant,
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
            ->subject(sprintf(
                $this->type === AlertesRetenue::LIBEREE ? 'Chantier %s : retenue de garantie libérée' : 'Chantier %s : retenue de garantie bientôt libérée',
                $this->chantier->numero
            ))
            ->greeting('Bonjour,')
            ->line($this->phrase())
            ->line('Cette alerte est envoyée automatiquement par l\'application. Aucun message n\'a été envoyé au client.')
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
            'type' => $this->type,
            'chantier_id' => $this->chantier->getKey(),
            'chantier_numero' => $this->chantier->numero,
            'client' => $this->chantier->client?->nomAffiche(),
            'date' => $this->date,
            'reste_retenu' => $this->montant,
            'regle' => AlertesRetenue::REGLE,
            'message' => $this->phrase(),
        ];
    }

    /**
     * Phrase complète, lisible telle quelle à l'écran.
     *
     * @return string
     */
    private function phrase(): string
    {
        $montant = number_format($this->montant, 2, ',', ' ');
        $date = Carbon::parse($this->date)->format('d/m/Y');
        $client = $this->chantier->client?->nomAffiche();
        $chantier = sprintf('Chantier %s%s', $this->chantier->numero, $client === null ? '' : ' ('.$client.')');

        return $this->type === AlertesRetenue::LIBEREE
            ? sprintf('%s : la retenue de garantie est libérée depuis le %s. Il reste %s € à réclamer au client.', $chantier, $date, $montant)
            : sprintf('%s : la retenue de garantie sera libérée le %s. %s € seront à réclamer au client.', $chantier, $date, $montant);
    }
}
