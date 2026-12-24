<?php

namespace App\Services\Chantiers;

use App\Models\Chantier;
use App\Models\User;
use App\Notifications\AlerteGarantie;
use App\Services\Devis\AutomatisationsDevis;
use App\Support\OrigineAction;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Les garanties légales d'un chantier (tâche 3.15, lot B, règles du 24 décembre 2026).
 *
 * Trois garanties partent de la date de réception, avec ou sans réserves :
 *  - parfait achèvement : 1 an (Code civil, article 1792-6) ;
 *  - bon fonctionnement : 2 ans (article 1792-3) ;
 *  - décennale : 10 ans (article 1792-4-1).
 *
 * Leurs dates de fin se calculent à chaque lecture : corriger la date de
 * réception les déplace. Sans réception, il n'y a pas de garantie.
 * Une garantie est en cours jusqu'à son jour anniversaire inclus.
 *
 * Une alerte interne : trente jours avant la fin du parfait achèvement,
 * s'il reste des réserves non levées. Elle part une seule fois, vers le
 * responsable du chantier et la Direction. Rien ne part vers le client.
 *
 * Ce service travaille dans l'entreprise courante.
 */
final class GarantiesChantier
{
    public const REGLE = 'garantie_reserves';

    public const PREAVIS_JOURS = 30;

    public const PARFAIT_ACHEVEMENT = 'parfait_achevement';

    /** Durée de chaque garantie, en années. */
    public const DUREES = [self::PARFAIT_ACHEVEMENT => 1, 'bon_fonctionnement' => 2, 'decennale' => 10];

    public const LIBELLES = [
        self::PARFAIT_ACHEVEMENT => 'Garantie de parfait achèvement',
        'bon_fonctionnement' => 'Garantie de bon fonctionnement',
        'decennale' => 'Garantie décennale',
    ];

    /**
     * La date de fin d'une garantie.
     *
     * @param Chantier $chantier
     * @param string $garantie Une clé de `DUREES`.
     * @return string|null AAAA-MM-JJ ; rien sans réception.
     */
    public static function fin(Chantier $chantier, string $garantie): ?string
    {
        if ($chantier->receptionne_le === null) {
            return null;
        }

        return Carbon::parse($chantier->receptionne_le->toDateString(), AutomatisationsDevis::fuseau())
            ->addYearsNoOverflow(self::DUREES[$garantie])
            ->toDateString();
    }

    /**
     * @param Chantier $chantier
     * @return bool La réception a été faite avec des réserves, et elles ne sont pas levées.
     */
    public static function reservesNonLevees(Chantier $chantier): bool
    {
        return $chantier->receptionne_le !== null && $chantier->reception_avec_reserves === true && $chantier->reserves_levees_le === null;
    }

    /**
     * Ce que la fiche d'un chantier dit de ses garanties.
     *
     * @param Chantier $chantier
     * @param Carbon|null $aujourdhui Jour de référence (aujourd'hui par défaut).
     * @return array{debut_le: string, reserves_non_levees: bool, liste: list<array<string, mixed>>}|null Rien sans réception.
     */
    public static function pour(Chantier $chantier, ?Carbon $aujourdhui = null): ?array
    {
        if ($chantier->receptionne_le === null) {
            return null;
        }
        $jour = ($aujourdhui ?? AutomatisationsDevis::aujourdhui())->copy()->startOfDay();
        $liste = [];
        foreach (self::DUREES as $garantie => $annees) {
            $fin = (string) self::fin($chantier, $garantie);
            $enCours = $jour->toDateString() <= $fin;
            $liste[] = [
                'garantie' => $garantie,
                'libelle' => self::LIBELLES[$garantie],
                'duree_ans' => $annees,
                'fin_le' => $fin,
                // En cours jusqu'au jour anniversaire inclus, puis échue.
                'etat' => $enCours ? 'en_cours' : 'echue',
                'jours_restants' => $enCours ? (int) round($jour->diffInDays(Carbon::parse($fin, AutomatisationsDevis::fuseau())->startOfDay(), false)) : 0,
            ];
        }

        return [
            'debut_le' => $chantier->receptionne_le->toDateString(),
            'reserves_non_levees' => self::reservesNonLevees($chantier),
            'liste' => $liste,
        ];
    }

    /**
     * Envoie les alertes « réserves non levées » dues pour l'entreprise courante.
     *
     * @param Carbon|null $aujourdhui Jour à traiter (aujourd'hui par défaut).
     * @return int Nombre de chantiers alertés.
     */
    public function executer(?Carbon $aujourdhui = null): int
    {
        $jour = ($aujourdhui ?? AutomatisationsDevis::aujourdhui())->copy()->startOfDay();
        $nombre = 0;

        $chantiers = Chantier::query()
            ->whereNotNull('receptionne_le')
            ->where('reception_avec_reserves', true)
            ->whereNull('reserves_levees_le')
            ->where('statut', '<>', 'annule')
            ->with('client')
            ->orderBy('id')
            ->get();

        foreach ($chantiers as $chantier) {
            try {
                $fin = (string) self::fin($chantier, self::PARFAIT_ACHEVEMENT);
                $debut = Carbon::parse($fin, AutomatisationsDevis::fuseau())->subDays(self::PREAVIS_JOURS)->toDateString();
                // Dans les trente derniers jours de la garantie, et pas déjà alerté pour cette date de fin.
                if ($jour->toDateString() < $debut || $jour->toDateString() > $fin || $chantier->garantie_alerte_pour?->toDateString() === $fin) {
                    continue;
                }
                $jours = (int) round($jour->diffInDays(Carbon::parse($fin, AutomatisationsDevis::fuseau())->startOfDay(), false));
                $chantier->forceFill(['garantie_alerte_pour' => $fin])->save();

                OrigineAction::systeme(self::REGLE, fn () => activity()
                    ->performedOn($chantier)
                    ->event('garantie_alerte')
                    ->withProperties(['garantie' => self::PARFAIT_ACHEVEMENT, 'fin_le' => $fin, 'jours' => $jours])
                    ->log(sprintf('Chantier %s : réserves non levées, la garantie de parfait achèvement finit le %s.', $chantier->numero, Carbon::parse($fin)->format('d/m/Y'))));

                foreach (self::destinataires($chantier) as $destinataire) {
                    // Un e-mail en échec ne bloque ni les autres destinataires ni les autres chantiers.
                    try {
                        $destinataire->notify(new AlerteGarantie($chantier, $fin, $jours));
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
     * Qui reçoit l'alerte : le responsable du chantier et la Direction.
     *
     * @param Chantier $chantier
     * @return \Illuminate\Support\Collection<int, User>
     */
    public static function destinataires(Chantier $chantier)
    {
        $direction = User::role(['Direction'])->where('tenant_id', $chantier->tenant_id)->orderBy('id')->get();
        $responsable = $chantier->responsable_id === null ? null : User::query()->where('tenant_id', $chantier->tenant_id)->find($chantier->responsable_id);

        return $direction
            ->when($responsable !== null, fn ($liste) => $liste->push($responsable))
            ->unique(fn (User $utilisateur): int => (int) $utilisateur->getKey())
            ->filter(fn (User $utilisateur): bool => $utilisateur->can('chantiers.voir'))
            ->values();
    }
}
