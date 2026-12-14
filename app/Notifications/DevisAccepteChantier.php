<?php

namespace App\Notifications;

use App\Models\Chantier;
use App\Models\Devis;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Alerte interne produite à l'acceptation d'un devis (tâche 3.9) : un
 * chantier est à planifier, ou un acompte est à émettre.
 *
 * Elle part à l'écran et par e-mail, uniquement vers un utilisateur de
 * l'entreprise. Aucun message ne part vers le client, et aucune facture
 * n'est créée : l'application prévient, un humain agit.
 */
class DevisAccepteChantier extends Notification
{
    public const CHANTIER_A_PLANIFIER = 'chantier_a_planifier';

    public const ACOMPTE_A_EMETTRE = 'acompte_a_emettre';

    /**
     * @param Chantier $chantier Chantier créé, ou rattaché au devis.
     * @param Devis $devis Devis accepté.
     * @param string $evenement Une des constantes de cette classe.
     * @param array<string, mixed> $contexte Pour l'acompte : `acompte_pct`, `acompte_ttc`.
     */
    public function __construct(
        public readonly Chantier $chantier,
        public readonly Devis $devis,
        public readonly string $evenement,
        public readonly array $contexte = [],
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
            ->subject($this->evenement === self::ACOMPTE_A_EMETTRE
                ? 'Chantier ' . $this->chantier->numero . ' : acompte à émettre'
                : 'Chantier ' . $this->chantier->numero . ' : à planifier')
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
            'evenement' => $this->evenement,
            'chantier_id' => $this->chantier->getKey(),
            'chantier_numero' => $this->chantier->numero,
            'chantier_titre' => $this->chantier->titre,
            'devis_id' => $this->devis->getKey(),
            'devis_numero' => $this->devis->numero,
            'regle' => 'devis_accepte',
            'contexte' => $this->contexte,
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
        $chantier = $this->chantier->numero . ' « ' . $this->chantier->titre . ' »';

        if ($this->evenement === self::ACOMPTE_A_EMETTRE) {
            return sprintf(
                'Le devis %s est accepté. Un acompte de %s %% est à émettre pour le chantier %s : %s TTC. La facture n\'est pas créée automatiquement.',
                $this->devis->numero,
                rtrim(rtrim(number_format((float) ($this->contexte['acompte_pct'] ?? 0), 2, ',', ''), '0'), ','),
                $chantier,
                number_format((float) ($this->contexte['acompte_ttc'] ?? 0), 2, ',', ' ')
            );
        }

        return sprintf(
            'Le devis %s est accepté. Le chantier %s est créé : il attend un responsable et des dates.',
            $this->devis->numero,
            $chantier
        );
    }
}
