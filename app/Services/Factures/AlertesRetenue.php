<?php

namespace App\Services\Factures;

use App\Models\Chantier;
use App\Models\Facture;
use App\Models\User;
use App\Notifications\AlerteRetenue;
use App\Services\Devis\AutomatisationsDevis;
use App\Services\Situations\LignesMarche;
use App\Support\OrigineAction;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Les alertes internes de la retenue de garantie (tâche 3.15, lot A).
 *
 * Chaque nuit, avec les rappels de règlement, pour chaque chantier qui a
 * encore une somme retenue :
 *  - trente jours avant la libération automatique : un préavis, « retenue à
 *    réclamer le … » ;
 *  - quand la retenue est libérée : une alerte, « retenue libérée ».
 *
 * Chaque alerte part une seule fois, à l'écran et par e-mail, vers
 * l'Administratif et la Direction. Rien ne part vers le client.
 * La libération automatique est écrite au journal comme une action du système.
 *
 * Ce service travaille dans l'entreprise courante.
 */
final class AlertesRetenue
{
    public const REGLE = 'retenue_liberation';

    public const PREAVIS_JOURS = 30;

    public const PREAVIS = 'preavis';

    public const LIBEREE = 'liberee';

    /**
     * Envoie les alertes dues pour l'entreprise courante.
     *
     * @param Carbon|null $aujourdhui Jour à traiter (aujourd'hui par défaut).
     * @return int Nombre de chantiers alertés.
     */
    public function executer(?Carbon $aujourdhui = null): int
    {
        $jour = ($aujourdhui ?? AutomatisationsDevis::aujourdhui())->copy()->startOfDay();
        $nombre = 0;

        // Les chantiers qui ont une facture émise, avec une retenue, pas encore réglée en entier.
        $concernes = Facture::query()
            ->where('statut', Facture::EMISE)
            ->where('type', '<>', Facture::AVOIR)
            ->where('retenue_montant', '>', 0)
            ->distinct()
            ->pluck('chantier_id')
            ->all();

        $chantiers = Chantier::query()
            ->whereIn('id', $concernes)
            ->where('retenue_alerte_niveau', '<', 2)
            ->with('client')
            ->orderBy('id')
            ->get();

        foreach ($chantiers as $chantier) {
            try {
                $reste = LiberationRetenue::resteRetenu($chantier);
                if ($reste <= 0) {
                    continue;
                }
                $etat = LiberationRetenue::etat($chantier, LignesMarche::devisAccepte($chantier)?->type_marche, $jour);

                if ($etat['liberee']) {
                    [$type, $niveau, $date] = [self::LIBEREE, 2, (string) $etat['liberee_le']];
                } elseif ($etat['prevue_le'] !== null && (int) $chantier->retenue_alerte_niveau < 1
                    && $jour->toDateString() >= Carbon::parse($etat['prevue_le'], AutomatisationsDevis::fuseau())->subDays(self::PREAVIS_JOURS)->toDateString()) {
                    [$type, $niveau, $date] = [self::PREAVIS, 1, (string) $etat['prevue_le']];
                } else {
                    continue;
                }

                $chantier->forceFill(['retenue_alerte_niveau' => $niveau])->save();
                $montant = $reste / 100;
                $origine = $etat['origine'];

                OrigineAction::systeme(self::REGLE, fn () => activity()
                    ->performedOn($chantier)
                    ->event('retenue_alerte')
                    ->withProperties(['type' => $type, 'date' => $date, 'origine' => $origine, 'reste_retenu' => $montant])
                    ->log(sprintf(
                        $type === self::LIBEREE ? 'Chantier %s : retenue de garantie libérée le %s (%s € à réclamer).' : 'Chantier %s : retenue de garantie à réclamer le %s (%s €).',
                        $chantier->numero,
                        Carbon::parse($date)->format('d/m/Y'),
                        number_format($montant, 2, ',', ' ')
                    )));

                foreach (self::destinataires($chantier) as $destinataire) {
                    // Un e-mail en échec ne bloque ni les autres destinataires ni les autres chantiers.
                    try {
                        $destinataire->notify(new AlerteRetenue($chantier, $type, $date, $montant));
                    } catch (Throwable $erreur) {
                        report($erreur);
                    }
                }
                $nombre++;
            } catch (Throwable $erreur) {
                report($erreur);
            }
        }

        return $nombre;
    }

    /**
     * Qui reçoit l'alerte : l'Administratif et la Direction, s'ils voient les factures.
     *
     * @param Chantier $chantier
     * @return \Illuminate\Support\Collection<int, User>
     */
    public static function destinataires(Chantier $chantier)
    {
        return User::role(['Administratif', 'Direction'])
            ->where('tenant_id', $chantier->tenant_id)
            ->orderBy('id')
            ->get()
            ->filter(fn (User $utilisateur): bool => $utilisateur->can('factures.voir'))
            ->values();
    }
}
