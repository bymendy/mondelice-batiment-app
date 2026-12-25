<?php

namespace App\Services\Chantiers;

use App\Models\Activity;
use App\Models\Chantier;
use App\Models\Facture;
use App\Models\SituationTravaux;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Le fil du chantier (tâche 3.15, lot D, règles du 25 décembre 2026).
 *
 * Une seule liste, pour un chantier, qui réunit tout ce que le journal a
 * écrit sur lui, sur ses situations de travaux et sur ses factures.
 *
 *  - Distinct : chaque ligne porte une famille (statut, chantier, travaux,
 *    facturation, garanties).
 *  - Ordonné : du plus récent au plus ancien ; à égalité de date, dans
 *    l'ordre inverse d'écriture.
 *  - En union : le journal est la seule source. Un changement de statut y
 *    est déjà écrit : il n'est pas repris une seconde fois depuis
 *    l'historique des statuts.
 *
 * Chaque famille suit son droit de voir : pas de ligne de facturation sans
 * factures.voir, pas de ligne de travaux sans situations_travaux.voir. Dans
 * la famille des garanties, la retenue de garantie est de l'argent : elle
 * demande factures.voir ; l'alerte des garanties légales ne demande que de
 * voir le chantier.
 *
 * Le fil ne fait que lire : le journal reste en écriture seule.
 * Ce service travaille dans l'entreprise courante.
 */
final class FilChantier
{
    public const STATUT = 'statut';

    public const CHANTIER = 'chantier';

    public const TRAVAUX = 'travaux';

    public const FACTURATION = 'facturation';

    public const GARANTIES = 'garanties';

    public const FAMILLES = [
        self::STATUT => 'Statut',
        self::CHANTIER => 'Chantier',
        self::TRAVAUX => 'Travaux',
        self::FACTURATION => 'Facturation',
        self::GARANTIES => 'Garanties',
    ];

    /** Les événements de la retenue de garantie, écrits sur le chantier. */
    public const RETENUE = [
        'retenue_forme', 'retenue_liberee', 'retenue_liberation_annulee', 'retenue_opposition', 'retenue_opposition_levee', 'retenue_alerte',
    ];

    /** Les événements des garanties légales, écrits sur le chantier. */
    public const GARANTIES_LEGALES = ['garantie_alerte'];

    public const PAR_PAGE = 25;

    public const PAR_PAGE_MAX = 100;

    /**
     * Les familles que ce lecteur a le droit de voir, avec leur libellé.
     *
     * @param User $lecteur
     * @return array<string, string>
     */
    public static function famillesVisibles(User $lecteur): array
    {
        $familles = self::FAMILLES;
        if (! $lecteur->can('situations_travaux.voir')) {
            unset($familles[self::TRAVAUX]);
        }
        if (! $lecteur->can('factures.voir')) {
            unset($familles[self::FACTURATION]);
        }

        return $familles;
    }

    /**
     * La famille d'une entrée du journal.
     *
     * @param Activity $entree
     * @return string
     */
    public static function famille(Activity $entree): string
    {
        if ($entree->subject_type === (new SituationTravaux())->getMorphClass()) {
            return self::TRAVAUX;
        }
        if ($entree->subject_type === (new Facture())->getMorphClass()) {
            return self::FACTURATION;
        }
        $evenement = (string) $entree->event;

        return match (true) {
            $evenement === 'statut' => self::STATUT,
            in_array($evenement, self::RETENUE, true), in_array($evenement, self::GARANTIES_LEGALES, true) => self::GARANTIES,
            default => self::CHANTIER,
        };
    }

    /**
     * Une page du fil, du plus récent au plus ancien.
     *
     * @param Chantier $chantier
     * @param User $lecteur
     * @param list<string> $familles Les familles demandées ; vide : toutes celles que le lecteur voit.
     * @param int $parPage
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public static function page(Chantier $chantier, User $lecteur, array $familles = [], int $parPage = self::PAR_PAGE): LengthAwarePaginator
    {
        $visibles = array_keys(self::famillesVisibles($lecteur));
        $voulues = $familles === [] ? $visibles : array_values(array_intersect($visibles, $familles));
        $retenue = $lecteur->can('factures.voir');
        $id = (int) $chantier->getKey();

        $requete = Activity::query()->where(function (Builder $toutes) use ($chantier, $id, $voulues, $retenue): void {
            // Aucune famille permise : aucune ligne.
            $toutes->whereRaw('1 = 0');

            // Ce qui est écrit sur le chantier lui-même : statut, chantier, garanties.
            $toutes->orWhere(function (Builder $sur) use ($chantier, $id, $voulues, $retenue): void {
                $sur->where('subject_type', $chantier->getMorphClass())->where('subject_id', $id)
                    ->where(function (Builder $evenements) use ($voulues, $retenue): void {
                        $evenements->whereRaw('1 = 0');
                        if (in_array(self::STATUT, $voulues, true)) {
                            $evenements->orWhere('event', 'statut');
                        }
                        if (in_array(self::CHANTIER, $voulues, true)) {
                            $evenements->orWhereNotIn('event', array_merge(['statut'], self::RETENUE, self::GARANTIES_LEGALES));
                        }
                        if (in_array(self::GARANTIES, $voulues, true)) {
                            // La retenue de garantie est de l'argent : elle suit le droit de voir les factures.
                            $evenements->orWhereIn('event', $retenue ? array_merge(self::RETENUE, self::GARANTIES_LEGALES) : self::GARANTIES_LEGALES);
                        }
                    });
            });

            // Ce qui est écrit sur ses situations et sur ses factures, même supprimées depuis :
            // l'entrée porte le numéro du chantier, ou son objet appartient encore au chantier.
            foreach ([[self::TRAVAUX, new SituationTravaux()], [self::FACTURATION, new Facture()]] as [$famille, $modele]) {
                if (! in_array($famille, $voulues, true)) {
                    continue;
                }
                $toutes->orWhere(function (Builder $sur) use ($modele, $id): void {
                    $sur->where('subject_type', $modele->getMorphClass())
                        ->where(function (Builder $lien) use ($modele, $id): void {
                            $lien->whereIn('subject_id', $modele->newQuery()->where('chantier_id', $id)->select('id'))
                                ->orWhereRaw("(properties->>'chantier_id') = ?", [(string) $id]);
                        });
                });
            }
        });

        $page = $requete
            ->with('causer')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(max(1, min(self::PAR_PAGE_MAX, $parPage)));

        // Les numéros des factures et des situations de la page, et les personnes qui ont déclenché une action du système.
        $entrees = collect($page->items());
        $identifiants = fn (string $type) => $entrees->where('subject_type', $type)->pluck('subject_id')->filter()->unique()->values()->all();
        $factures = Facture::query()->whereIn('id', $identifiants((new Facture())->getMorphClass()))->pluck('numero', 'id');
        $situations = SituationTravaux::query()->whereIn('id', $identifiants((new SituationTravaux())->getMorphClass()))->pluck('numero', 'id');
        $declencheurs = User::query()
            ->whereIn('id', $entrees->map(fn (Activity $e): mixed => $e->properties['declenche_par'] ?? null)->filter()->unique()->values()->all())
            ->pluck('name', 'id');

        $page->through(fn (Activity $entree): array => self::ligne($entree, $chantier, $factures, $situations, $declencheurs));

        return $page;
    }

    /**
     * Une ligne du fil, prête à afficher.
     *
     * @param Activity $entree
     * @param Chantier $chantier
     * @param \Illuminate\Support\Collection<int, string|null> $factures Numéro des factures, par identifiant.
     * @param \Illuminate\Support\Collection<int, int|null> $situations Numéro des situations, par identifiant.
     * @param \Illuminate\Support\Collection<int, string> $declencheurs Nom des personnes, par identifiant.
     * @return array<string, mixed>
     */
    private static function ligne(Activity $entree, Chantier $chantier, $factures, $situations, $declencheurs): array
    {
        $famille = self::famille($entree);
        $detail = $entree->properties === null ? [] : $entree->properties->toArray();
        $systeme = (string) $entree->triggered_by === 'system';
        $declenche = $detail['declenche_par'] ?? null;
        unset($detail['declenche_par']);

        $objet = match ($famille) {
            self::TRAVAUX => ['type' => 'situation', 'id' => (int) $entree->subject_id, 'numero' => $situations[(int) $entree->subject_id] ?? ($detail['numero'] ?? null)],
            self::FACTURATION => ['type' => 'facture', 'id' => (int) $entree->subject_id, 'numero' => $factures[(int) $entree->subject_id] ?? ($detail['numero'] ?? null)],
            default => ['type' => 'chantier', 'id' => (int) $chantier->getKey(), 'numero' => $chantier->numero],
        };

        return [
            'id' => (int) $entree->getKey(),
            'date' => $entree->created_at?->toIso8601String(),
            'famille' => $famille,
            'famille_libelle' => self::FAMILLES[$famille],
            'evenement' => (string) $entree->event,
            'phrase' => (string) $entree->description,
            'auteur' => [
                // Une action du système n'a pas d'auteur humain : elle porte le nom de sa règle,
                // et, quand il y en a une, la personne dont le geste l'a déclenchée.
                'type' => $systeme ? 'application' : 'personne',
                'nom' => $systeme ? 'Application' : $entree->causer?->name,
                'regle' => $systeme ? $entree->automation_rule : null,
                'declenche_par' => $declenche === null ? null : ($declencheurs[(int) $declenche] ?? null),
            ],
            'objet' => $objet,
            'detail' => $detail,
        ];
    }
}
