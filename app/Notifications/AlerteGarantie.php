<?php

namespace App\Notifications;

use App\Models\Chantier;
use App\Services\Chantiers\GarantiesChantier;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Alerte interne des garanties (tâche 3.15, lot B) : la garantie de parfait
 * achèvement finit dans moins de trente jours, et des réserves ne sont pas levées.
 *
 * Elle part à l'écran et par e-mail, uniquement vers le responsable du
 * chantier et la Direction. Aucun message ne part vers le client.
 */
class AlerteGarantie extends Notification
{
    public const EVENEMENT = 'garantie_alerte';

    /**
     * @param Chantier $chantier
     * @param string $fin AAAA-MM-JJ : la fin de la garantie de parfait achèvement.
     * @param int $jours Jours restants avant cette fin.
     */
    public function __construct(
        public readonly Chantier $chantier,
        public readonly string $fin,
        public readonly int $jours,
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
            ->subject(sprintf('Chantier %s : réserves non levées, fin du parfait achèvement', $this->chantier->numero))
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
            'garantie' => GarantiesChantier::PARFAIT_ACHEVEMENT,
            'chantier_id' => $this->chantier->getKey(),
            'chantier_numero' => $this->chantier->numero,
            'client' => $this->chantier->client?->nomAffiche(),
            'fin_le' => $this->fin,
            'jours' => $this->jours,
            'regle' => GarantiesChantier::REGLE,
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
        $client = $this->chantier->client?->nomAffiche();

        return sprintf(
            'Chantier %s%s : des réserves ne sont pas levées, et la garantie de parfait achèvement finit le %s (%s). Levez les réserves, ou notez leur levée, avant cette date.',
            $this->chantier->numero,
            $client === null ? '' : ' ('.$client.')',
            Carbon::parse($this->fin)->format('d/m/Y'),
            $this->jours <= 0 ? 'aujourd\'hui' : ($this->jours === 1 ? 'dans 1 jour' : 'dans '.$this->jours.' jours')
        );
    }
}
