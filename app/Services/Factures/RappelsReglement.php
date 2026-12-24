<?php

namespace App\Services\Factures;

use App\Enums\TypeClient;
use App\Models\Facture;
use App\Models\Paiement;
use App\Models\Parametre;
use App\Models\User;
use App\Notifications\RappelReglement;
use App\Services\Devis\AutomatisationsDevis;
use App\Support\OrigineAction;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Les rappels de règlement (décision du 16 novembre 2026, règles du 23 décembre 2026).
 *
 * Chaque nuit, pour chaque entreprise, la commande `factures:rappels` cherche
 * les factures émises qui ne sont pas réglées en entier. Quatre rappels :
 * le premier après le délai réglé par l'entreprise (15 jours par défaut),
 * le deuxième une semaine plus tard, le troisième et le quatrième trois jours
 * plus tard chacun.
 *
 *  - Le délai part de l'échéance de la facture ; après un paiement partiel,
 *    il repart de la date de ce paiement.
 *  - Rappels 1 à 3 : à l'Administratif. Rappel 4 : à la Direction et à l'Administratif.
 *  - Chaque rappel part une seule fois, à l'écran et par e-mail, vers des
 *    utilisateurs de l'entreprise. Rien ne part vers le client.
 *  - Pas de rappel pour une collectivité, ni pour une facture en litige, ni
 *    si l'entreprise a désactivé les rappels.
 *
 * Ce service travaille dans l'entreprise courante.
 */
final class RappelsReglement
{
    public const REGLE = 'facture_rappel';

    /** Jours ajoutés au délai pour chaque rappel : 1er, 2e (+ 1 semaine), 3e (+ 3 jours), 4e (+ 3 jours). */
    public const ECARTS = [1 => 0, 2 => 7, 3 => 10, 4 => 13];

    /**
     * @return bool Les rappels sont-ils actifs pour l'entreprise courante ?
     */
    public static function actifs(): bool
    {
        return (bool) Parametre::lire('rappels_reglement_actifs');
    }

    /**
     * Les seuils des quatre rappels, en jours après le départ du délai.
     *
     * @return array{1: int, 2: int, 3: int, 4: int}
     */
    public static function seuils(): array
    {
        $delai = max(0, (int) Parametre::lire('rappels_reglement_delai_jours'));

        return array_map(fn (int $ecart): int => $delai + $ecart, self::ECARTS);
    }

    /**
     * Le jour d'où part le délai : l'échéance, ou le dernier paiement s'il est plus récent.
     *
     * Tâche 3.15, lot A : s'il ne reste que la retenue de garantie, le délai part de sa libération.
     *
     * @param Facture $facture
     * @param Carbon|null $aujourdhui Jour de référence (aujourd'hui par défaut).
     * @return string|null AAAA-MM-JJ ; rien pour une facture sans échéance.
     */
    public static function depart(Facture $facture, ?Carbon $aujourdhui = null): ?string
    {
        if ($facture->echeance_le === null) {
            return null;
        }
        $echeance = $facture->echeance_le->toDateString();
        $dernier = $facture->paiements
            ->where('statut', Paiement::ACTIF)
            ->max(fn (Paiement $p): string => $p->date_paiement->toDateString());

        $depart = $dernier !== null && $dernier > $echeance ? $dernier : $echeance;
        $retenue = (int) round(((float) $facture->retenue_montant) * 100);
        if ($retenue > 0 && GestionReglements::resteDu($facture) <= $retenue) {
            $liberee = LiberationRetenue::pourFacture($facture, $aujourdhui);
            $depart = $liberee !== null && $liberee > $depart ? $liberee : $depart;
        }

        return $depart;
    }

    /**
     * Pourquoi cette facture ne reçoit pas de rappel, s'il y a une raison.
     *
     * @param Facture $facture
     * @param Carbon|null $aujourdhui Jour de référence (aujourd'hui par défaut).
     * @return string|null sans_objet, desactive, collectivite ou litige ; rien : elle est rappelée.
     */
    public static function suspension(Facture $facture, ?Carbon $aujourdhui = null): ?string
    {
        if ((string) $facture->statut !== Facture::EMISE || (string) $facture->type === Facture::AVOIR || GestionReglements::resteExigible($facture, $aujourdhui) <= 0) {
            return 'sans_objet';
        }
        if (! self::actifs()) {
            return 'desactive';
        }
        if (self::typeClient($facture) === TypeClient::Collectivite->value) {
            return 'collectivite';
        }

        return $facture->litige ? 'litige' : null;
    }

    /**
     * Ce que la fiche d'une facture dit de ses rappels.
     *
     * @param Facture $facture
     * @return array{niveau: int, dernier_le: string|null, prochain_le: string|null, suspendu: string|null}
     */
    public static function pour(Facture $facture): array
    {
        $niveau = (int) $facture->rappel_niveau;
        $suspendu = self::suspension($facture);
        $depart = self::depart($facture);
        $prochain = null;
        if ($suspendu === null && $depart !== null && $niveau < 4) {
            $prochain = Carbon::parse($depart, AutomatisationsDevis::fuseau())->addDays(self::seuils()[$niveau + 1])->toDateString();
        }

        return [
            'niveau' => $niveau,
            'dernier_le' => $facture->rappel_le?->toDateString(),
            'prochain_le' => $prochain,
            'suspendu' => $suspendu,
        ];
    }

    /**
     * Envoie les rappels dus pour l'entreprise courante.
     *
     * @param Carbon|null $aujourdhui Jour à traiter (aujourd'hui par défaut).
     * @return int Nombre de factures rappelées.
     */
    public function executer(?Carbon $aujourdhui = null): int
    {
        if (! self::actifs()) {
            return 0;
        }
        $jour = ($aujourdhui ?? AutomatisationsDevis::aujourdhui())->copy()->startOfDay();
        $seuils = self::seuils();
        $nombre = 0;

        $factures = Facture::query()
            ->where('statut', Facture::EMISE)
            ->where('type', '<>', Facture::AVOIR)
            ->where('litige', false)
            ->whereNotNull('echeance_le')
            ->where('rappel_niveau', '<', 4)
            ->with(['client', 'paiements', 'chantier', 'devis'])
            ->orderBy('id')
            ->get();

        foreach ($factures as $facture) {
            try {
                if (self::suspension($facture, $jour) !== null) {
                    continue;
                }
                $depart = Carbon::parse((string) self::depart($facture, $jour), AutomatisationsDevis::fuseau())->startOfDay();
                $jours = (int) round($depart->diffInDays($jour, false));
                $niveau = 0;
                foreach ($seuils as $rang => $seuil) {
                    $niveau = $jours >= $seuil ? $rang : $niveau;
                }
                if ($niveau <= (int) $facture->rappel_niveau) {
                    continue;
                }

                $facture->forceFill(['rappel_niveau' => $niveau, 'rappel_le' => $jour->toDateString()])->save();
                $reste = GestionReglements::resteExigible($facture, $jour) / 100;

                OrigineAction::systeme(self::REGLE, fn () => activity()
                    ->performedOn($facture)
                    ->event('rappel_reglement')
                    ->withProperties(['niveau' => $niveau, 'jours' => $jours, 'reste_du' => $reste])
                    ->log(sprintf('Facture %s : rappel de règlement n° %d (reste dû : %s €).', $facture->numero, $niveau, number_format($reste, 2, ',', ' '))));

                foreach (self::destinataires($facture, $niveau) as $destinataire) {
                    // Un e-mail en échec ne bloque ni les autres destinataires ni les autres factures.
                    try {
                        $destinataire->notify(new RappelReglement($facture, $niveau, $jours, $reste));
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
     * Qui reçoit le rappel : l'Administratif ; au quatrième, la Direction aussi.
     *
     * @param Facture $facture
     * @param int $niveau
     * @return \Illuminate\Support\Collection<int, User>
     */
    public static function destinataires(Facture $facture, int $niveau)
    {
        return User::role($niveau >= 4 ? ['Administratif', 'Direction'] : ['Administratif'])
            ->where('tenant_id', $facture->tenant_id)
            ->orderBy('id')
            ->get()
            ->filter(fn (User $utilisateur): bool => $utilisateur->can('factures.voir'))
            ->values();
    }

    /**
     * Le type du client : celui qui a été copié à la validation, à défaut celui de sa fiche.
     *
     * @param Facture $facture
     * @return string|null
     */
    private static function typeClient(Facture $facture): ?string
    {
        return $facture->client_fige['type'] ?? $facture->client?->type?->value;
    }
}
