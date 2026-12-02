<?php

namespace App\Notifications;

use App\Models\Devis;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Alerte interne produite par une automatisation des devis (tâche 3.7, lot A) :
 * relance à faire, fin de validité proche, devis expiré, dérogation expirée,
 * autres devis encore ouverts sur une affaire gagnée (le devis porté est
 * alors un devis du destinataire, jamais le devis accepté d'un autre).
 *
 * Elle part à l'écran et par e-mail, uniquement vers un utilisateur de
 * l'entreprise. Aucun e-mail ne part vers le client : l'application propose,
 * un humain agit (décision du 2 décembre 2026).
 */
class AutomatisationDevis extends Notification
{
    public const RELANCE_1 = 'relance_1';

    public const RELANCE_2 = 'relance_2';

    public const RELANCE_3 = 'relance_3';

    public const FIN_VALIDITE = 'fin_validite';

    public const DEVIS_EXPIRE = 'devis_expire';

    public const DEROGATION_EXPIREE = 'derogation_expiree';

    public const AUTRES_DEVIS_OUVERTS = 'autres_devis_ouverts';

    /**
     * @param Devis $devis Devis concerné.
     * @param string $evenement Une des constantes de cette classe.
     * @param array<string, mixed> $contexte Selon l'événement : `jours`, `date`, `motif`, `devis` (numéros), `regle`.
     */
    public function __construct(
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
            ->subject($this->sujet())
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
            'devis_id' => $this->devis->getKey(),
            'devis_numero' => $this->devis->numero,
            'devis_titre' => $this->devis->titre,
            'regle' => $this->contexte['regle'] ?? null,
            'contexte' => $this->contexte,
            'message' => $this->phrase(),
        ];
    }

    /**
     * @return string
     */
    private function reference(): string
    {
        $numero = (string) ($this->devis->numero ?? '#' . $this->devis->getKey());

        return $this->devis->titre ? $numero . ' « ' . $this->devis->titre . ' »' : $numero;
    }

    /**
     * @return string
     */
    private function sujet(): string
    {
        $numero = (string) ($this->devis->numero ?? '#' . $this->devis->getKey());

        return match ($this->evenement) {
            self::RELANCE_1, self::RELANCE_2 => 'Devis ' . $numero . ' : relance à faire',
            self::RELANCE_3 => 'Devis ' . $numero . ' : toujours sans réponse',
            self::FIN_VALIDITE => 'Devis ' . $numero . ' : fin de validité proche',
            self::DEVIS_EXPIRE => 'Devis ' . $numero . ' : expiré',
            self::DEROGATION_EXPIREE => 'Devis ' . $numero . ' : demande de dérogation expirée',
            default => 'Affaire gagnée : des devis sont encore ouverts',
        };
    }

    /**
     * Phrase complète, lisible telle quelle à l'écran.
     *
     * @return string
     */
    private function phrase(): string
    {
        $jours = (int) ($this->contexte['jours'] ?? 0);
        $depuis = $jours === 1 ? 'il y a 1 jour' : "il y a {$jours} jours";
        $date = (string) ($this->contexte['date'] ?? '');

        return match ($this->evenement) {
            self::RELANCE_1 => sprintf('Le devis %s a été envoyé %s et reste sans réponse. Une première relance est à faire.', $this->reference(), $depuis),
            self::RELANCE_2 => sprintf('Le devis %s a été envoyé %s et reste sans réponse. Une deuxième relance est à faire.', $this->reference(), $depuis),
            self::RELANCE_3 => sprintf('Le devis %s est sans réponse depuis %d jours. Appelez le client, ou clôturez l\'affaire.', $this->reference(), $jours),
            self::FIN_VALIDITE => $jours <= 0
                ? sprintf('Le devis %s arrive en fin de validité aujourd\'hui (%s).', $this->reference(), $date)
                : sprintf('Le devis %s arrive en fin de validité le %s, dans %d jour%s.', $this->reference(), $date, $jours, $jours > 1 ? 's' : ''),
            self::DEVIS_EXPIRE => sprintf('Le devis %s a expiré : sa validité s\'est terminée le %s. Pour le reprendre, créez une nouvelle version.', $this->reference(), $date),
            self::DEROGATION_EXPIREE => sprintf('Votre demande de dérogation sur le devis %s a expiré. %s', $this->reference(), (string) ($this->contexte['motif'] ?? '')),
            default => sprintf(
                'Un autre devis de la même affaire a été accepté. Vos devis encore ouverts sur cette affaire : %s. Annulez-les, ou supprimez les brouillons, s\'ils ne sont plus utiles.',
                implode(', ', (array) ($this->contexte['devis'] ?? []))
            ),
        };
    }
}
