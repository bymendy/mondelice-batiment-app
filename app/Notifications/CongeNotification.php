<?php

namespace App\Notifications;

use App\Models\Conge;
use Illuminate\Notifications\Notification;

/**
 * Alerte interne sur une demande de congé (tâche 3.11, lot PL2).
 *
 * Elle part à l'écran seulement, vers un utilisateur de l'entreprise :
 * l'e-mail viendra avec le choix du fournisseur d'e-mail. Elle ne porte ni le
 * type du congé, ni le commentaire.
 */
class CongeNotification extends Notification
{
    public const A_VALIDER = 'conge_a_valider';

    public const SAISI_POUR_VOUS = 'conge_saisi_pour_vous';

    public const VALIDE = 'conge_valide';

    public const REFUSE = 'conge_refuse';

    public const ANNULE = 'conge_annule';

    public const ANNULATION_DEMANDEE = 'conge_annulation_demandee';

    public const ANNULATION_REFUSEE = 'conge_annulation_refusee';

    /**
     * @param Conge $conge
     * @param string $evenement Une des constantes de cette classe.
     */
    public function __construct(
        public readonly Conge $conge,
        public readonly string $evenement,
    ) {
    }

    /**
     * @param object $notifiable
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @param object $notifiable
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'evenement' => $this->evenement,
            'conge_id' => $this->conge->getKey(),
            'utilisateur_id' => $this->conge->utilisateur_id,
            'utilisateur' => $this->conge->utilisateur?->name,
            'premier_jour' => $this->conge->premier_jour->toDateString(),
            'dernier_jour' => $this->conge->dernier_jour->toDateString(),
            'message' => $this->phrase(),
        ];
    }

    /**
     * @return string
     */
    private function phrase(): string
    {
        $qui = $this->conge->utilisateur?->name ?? 'Un salarié';
        $periode = sprintf('du %s au %s', $this->conge->premier_jour->format('d/m/Y'), $this->conge->dernier_jour->format('d/m/Y'));

        return match ($this->evenement) {
            self::A_VALIDER => sprintf('%s demande un congé %s : à valider ou à refuser.', $qui, $periode),
            self::SAISI_POUR_VOUS => sprintf('Une demande de congé %s a été saisie pour vous.', $periode),
            self::VALIDE => sprintf('Votre congé %s est validé.', $periode),
            self::REFUSE => sprintf('Votre demande de congé %s est refusée.', $periode),
            self::ANNULE => sprintf('Votre congé %s est annulé.', $periode),
            self::ANNULATION_DEMANDEE => sprintf('%s demande l\'annulation de son congé %s.', $qui, $periode),
            self::ANNULATION_REFUSEE => sprintf('L\'annulation de votre congé %s est refusée : il reste validé.', $periode),
            default => sprintf('Congé %s.', $periode),
        };
    }
}
