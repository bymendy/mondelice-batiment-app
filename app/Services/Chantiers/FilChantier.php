<?php

namespace App\Services\Chantiers;

use App\Models\Activity;
use App\Models\Chantier;
use App\Models\CommandeFournisseur;
use App\Models\Facture;
use App\Models\Intervention;
use App\Models\Outil;
use App\Models\Pointage;
use App\Models\SituationTravaux;
use App\Models\Stock;
use App\Models\User;
use App\Services\Outillage\DroitsOutillage;
use App\Services\Planning\GestionPlanning;
use App\Services\Pointages\FichePointage;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Le fil du chantier (tâche 3.15, lots D et E, règles du 25 décembre 2026).
 *
 * Une seule liste, pour un chantier, qui réunit tout ce que le journal a
 * écrit sur lui, sur ses situations de travaux, sur ses factures (lot D),
 * et sur ses commandes, son stock, son planning et son outillage (lot E).
 * Les heures pointées y sont résumées : une ligne par jour.
 *
 *  - Distinct : chaque ligne porte une famille.
 *  - Ordonné : du plus récent au plus ancien ; à égalité de date, dans
 *    l'ordre inverse d'écriture.
 *  - En union : le journal est la seule source des lignes écrites. Un
 *    changement de statut y est déjà : il n'est pas repris une seconde
 *    fois depuis l'historique des statuts.
 *
 * Chaque famille suit son droit de voir. Dans la famille des garanties, la
 * retenue de garantie est de l'argent : elle demande factures.voir ; l'alerte
 * des garanties légales ne demande que de voir le chantier. Dans la famille
 * des achats, les mouvements de stock demandent en plus stock.voir, et leurs
 * prix d'achat sont retirés pour qui ne voit pas les prix d'achat.
 *
 * Les pointages sont des données personnelles : la ligne du jour donne un
 * nombre de personnes et un total d'heures, sans nommer personne. Le détail
 * reste dans le module Pointages, qui a ses propres droits.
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

    public const ACHATS = 'achats';

    public const PLANNING = 'planning';

    public const POINTAGES = 'pointages';

    public const OUTILLAGE = 'outillage';

    public const FAMILLES = [
        self::STATUT => 'Statut',
        self::CHANTIER => 'Chantier',
        self::TRAVAUX => 'Travaux',
        self::FACTURATION => 'Facturation',
        self::GARANTIES => 'Garanties',
        self::ACHATS => 'Achats',
        self::PLANNING => 'Planning',
        self::POINTAGES => 'Pointages',
        self::OUTILLAGE => 'Outillage',
    ];

    /** Les événements de la retenue de garantie, écrits sur le chantier. */
    public const RETENUE = [
        'retenue_forme', 'retenue_liberee', 'retenue_liberation_annulee', 'retenue_opposition', 'retenue_opposition_levee', 'retenue_alerte',
    ];

    /** Les événements des garanties légales, écrits sur le chantier. */
    public const GARANTIES_LEGALES = ['garantie_alerte'];

    /** Les prix d'achat écrits dans le détail d'un mouvement de stock. */
    public const PRIX_ACHAT = ['cout_unitaire_ht', 'montant_ht'];

    public const PAR_PAGE = 25;

    public const PAR_PAGE_MAX = 100;

    /**
     * Les familles que ce lecteur a le droit de voir pour ce chantier, avec leur libellé.
     *
     * @param User $lecteur
     * @param Chantier $chantier
     * @return array<string, string>
     */
    public static function famillesVisibles(User $lecteur, Chantier $chantier): array
    {
        $droits = [
            self::TRAVAUX => $lecteur->can('situations_travaux.voir'),
            self::FACTURATION => $lecteur->can('factures.voir'),
            self::ACHATS => $lecteur->can('commandes_fournisseur.voir'),
            self::PLANNING => $lecteur->can('planning.voir'),
            // La règle de la fiche du chantier : la Direction, et le conducteur responsable du chantier.
            self::POINTAGES => FichePointage::duChantier($chantier, $lecteur) !== null,
            self::OUTILLAGE => DroitsOutillage::voit($lecteur),
        ];

        return array_filter(self::FAMILLES, fn (string $famille): bool => $droits[$famille] ?? true, ARRAY_FILTER_USE_KEY);
    }

    /**
     * La famille d'une entrée du journal.
     *
     * @param Activity $entree
     * @return string
     */
    public static function famille(Activity $entree): string
    {
        $parObjet = [
            (new SituationTravaux())->getMorphClass() => self::TRAVAUX,
            (new Facture())->getMorphClass() => self::FACTURATION,
            (new CommandeFournisseur())->getMorphClass() => self::ACHATS,
            (new Stock())->getMorphClass() => self::ACHATS,
            (new Intervention())->getMorphClass() => self::PLANNING,
            (new Outil())->getMorphClass() => self::OUTILLAGE,
        ];
        if (isset($parObjet[(string) $entree->subject_type])) {
            return $parObjet[(string) $entree->subject_type];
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
        $visibles = array_keys(self::famillesVisibles($lecteur, $chantier));
        $voulues = $familles === [] ? $visibles : array_values(array_intersect($visibles, $familles));
        $id = (int) $chantier->getKey();

        // Les lignes écrites : le journal. Une colonne pour l'ordre, une pour retrouver l'entrée.
        $lignes = self::journal($chantier, $lecteur, $voulues)
            ->selectRaw('id as journal_id, created_at as tri, null::date as jour')
            ->toBase();

        // Les heures pointées : une ligne par jour, placée à la fin de sa journée.
        if (in_array(self::POINTAGES, $voulues, true)) {
            $lignes->unionAll(
                Pointage::query()
                    ->where('chantier_id', $id)
                    ->where('statut', Pointage::ACTIF)
                    ->groupBy('jour')
                    // Le fuseau est une constante du code, pas une saisie.
                    ->selectRaw(sprintf("null::bigint as journal_id, ((jour + time '23:59:59') at time zone '%s') at time zone 'UTC' as tri, jour", GestionPlanning::FUSEAU))
                    ->toBase()
            );
        }

        $page = DB::query()
            ->fromSub($lignes, 'fil')
            ->orderByDesc('tri')
            ->orderByRaw('journal_id desc nulls first')
            ->paginate(max(1, min(self::PAR_PAGE_MAX, $parPage)));

        // Ce qu'il faut pour écrire les lignes de cette page.
        $elements = collect($page->items());
        $entrees = Activity::query()->whereIn('id', $elements->pluck('journal_id')->filter()->values()->all())->with('causer')->get()->keyBy('id');
        $jours = $elements->whereNull('journal_id')->map(fn (object $e): string => substr((string) $e->jour, 0, 10))->values()->all();
        $pointages = $jours === [] ? collect() : Pointage::query()
            ->where('chantier_id', $id)
            ->where('statut', Pointage::ACTIF)
            ->whereIn('jour', $jours)
            ->groupBy('jour')
            ->selectRaw('jour, count(distinct utilisateur_id) as personnes, sum(duree_minutes) as minutes')
            ->toBase()
            ->get()
            ->keyBy(fn (object $l): string => substr((string) $l->jour, 0, 10));

        $identifiants = fn (string $type): array => $entrees->where('subject_type', $type)->pluck('subject_id')->filter()->unique()->values()->all();
        $numeros = [
            'facture' => Facture::query()->whereIn('id', $identifiants((new Facture())->getMorphClass()))->pluck('numero', 'id'),
            'situation' => SituationTravaux::query()->whereIn('id', $identifiants((new SituationTravaux())->getMorphClass()))->pluck('numero', 'id'),
            'commande' => CommandeFournisseur::withTrashed()->whereIn('id', $identifiants((new CommandeFournisseur())->getMorphClass()))->pluck('numero', 'id'),
            'outil' => Outil::withTrashed()->whereIn('id', $identifiants((new Outil())->getMorphClass()))->pluck('numero', 'id'),
        ];
        $declencheurs = User::query()
            ->whereIn('id', $entrees->map(fn (Activity $e): mixed => $e->properties['declenche_par'] ?? null)->filter()->unique()->values()->all())
            ->pluck('name', 'id');
        $prix = $lecteur->can('bibliotheque.voir_prix_achat');

        $page->through(function (object $element) use ($chantier, $entrees, $pointages, $numeros, $declencheurs, $prix): array {
            if ($element->journal_id === null) {
                $jour = substr((string) $element->jour, 0, 10);

                return self::lignePointages($chantier, $jour, (int) ($pointages[$jour]->personnes ?? 0), (int) ($pointages[$jour]->minutes ?? 0));
            }

            return self::ligne($entrees[(int) $element->journal_id], $chantier, $numeros, $declencheurs, $prix);
        });

        return $page;
    }

    /**
     * Les entrées du journal qui appartiennent au fil, pour les familles voulues.
     *
     * @param Chantier $chantier
     * @param User $lecteur
     * @param list<string> $voulues Les familles voulues, déjà limitées à celles que le lecteur voit.
     * @return Builder<Activity>
     */
    private static function journal(Chantier $chantier, User $lecteur, array $voulues): Builder
    {
        $id = (int) $chantier->getKey();
        $retenue = $lecteur->can('factures.voir');
        $stock = $lecteur->can('stock.voir');
        $veut = fn (string $famille): bool => in_array($famille, $voulues, true);
        // L'entrée porte le chantier dans son détail : celui qu'elle concerne, ou celui d'avant un déplacement.
        $porte = function (Builder $lien, bool $avant = false) use ($id): void {
            $lien->orWhereRaw("(properties->>'chantier_id') = ?", [(string) $id]);
            if ($avant) {
                $lien->orWhereRaw("(properties->>'chantier_avant_id') = ?", [(string) $id]);
            }
        };

        return Activity::query()->where(function (Builder $toutes) use ($chantier, $id, $retenue, $stock, $veut, $porte): void {
            // Aucune famille permise : aucune ligne.
            $toutes->whereRaw('1 = 0');

            // Ce qui est écrit sur le chantier lui-même : statut, chantier, garanties.
            $toutes->orWhere(function (Builder $sur) use ($chantier, $id, $retenue, $veut): void {
                $sur->where('subject_type', $chantier->getMorphClass())->where('subject_id', $id)
                    ->where(function (Builder $evenements) use ($retenue, $veut): void {
                        $evenements->whereRaw('1 = 0');
                        if ($veut(self::STATUT)) {
                            $evenements->orWhere('event', 'statut');
                        }
                        if ($veut(self::CHANTIER)) {
                            $evenements->orWhereNotIn('event', array_merge(['statut'], self::RETENUE, self::GARANTIES_LEGALES));
                        }
                        if ($veut(self::GARANTIES)) {
                            // La retenue de garantie est de l'argent : elle suit le droit de voir les factures.
                            $evenements->orWhereIn('event', $retenue ? array_merge(self::RETENUE, self::GARANTIES_LEGALES) : self::GARANTIES_LEGALES);
                        }
                    });
            });

            // Ses situations, ses factures et ses interventions, même supprimées depuis :
            // l'entrée porte le chantier, ou son objet appartient encore au chantier.
            // Une intervention peut changer de chantier : l'ancien chantier garde ce qui le concernait.
            foreach ([[self::TRAVAUX, new SituationTravaux(), false], [self::FACTURATION, new Facture(), false], [self::PLANNING, new Intervention(), true]] as [$famille, $modele, $avant]) {
                if (! $veut($famille)) {
                    continue;
                }
                $toutes->orWhere(function (Builder $sur) use ($modele, $id, $porte, $avant): void {
                    $sur->where('subject_type', $modele->getMorphClass())
                        ->where(function (Builder $lien) use ($modele, $id, $porte, $avant): void {
                            $lien->whereIn('subject_id', $modele->newQuery()->where('chantier_id', $id)->select('id'));
                            $porte($lien, $avant);
                        });
                });
            }

            if ($veut(self::ACHATS)) {
                // Ses commandes : une commande en brouillon peut changer de chantier, ses lignes
                // suivent donc son chantier actuel. Une commande supprimée garde le sien.
                $toutes->orWhere(function (Builder $sur) use ($id): void {
                    $sur->where('subject_type', (new CommandeFournisseur())->getMorphClass())
                        ->whereIn('subject_id', CommandeFournisseur::withTrashed()->where('chantier_id', $id)->select('id'));
                });
                // Ses mouvements de stock (sorties, retours), pour qui voit le stock.
                if ($stock) {
                    $toutes->orWhere(function (Builder $sur) use ($id): void {
                        $sur->where('subject_type', (new Stock())->getMorphClass())
                            ->whereRaw("(properties->>'chantier_id') = ?", [(string) $id]);
                    });
                }
            }

            if ($veut(self::OUTILLAGE)) {
                // Les mouvements d'outils vers le chantier, ou pendant que l'outil y était (retour,
                // panne, perte...). La fiche d'un outil (création, modification, suppression)
                // ne concerne aucun chantier.
                $toutes->orWhere(function (Builder $sur) use ($porte): void {
                    $sur->where('subject_type', (new Outil())->getMorphClass())->where('event', 'like', 'outil\_%')
                        ->where(function (Builder $lien) use ($porte): void {
                            $lien->whereRaw('1 = 0');
                            $porte($lien, true);
                        });
                });
            }
        });
    }

    /**
     * Une ligne du fil, prête à afficher.
     *
     * @param Activity $entree
     * @param Chantier $chantier
     * @param array<string, \Illuminate\Support\Collection<int, mixed>> $numeros Numéros des objets, par type puis par identifiant.
     * @param \Illuminate\Support\Collection<int, string> $declencheurs Nom des personnes, par identifiant.
     * @param bool $prix Le lecteur voit les prix d'achat.
     * @return array<string, mixed>
     */
    private static function ligne(Activity $entree, Chantier $chantier, array $numeros, $declencheurs, bool $prix): array
    {
        $famille = self::famille($entree);
        $detail = $entree->properties === null ? [] : $entree->properties->toArray();
        $systeme = (string) $entree->triggered_by === 'system';
        $declenche = $detail['declenche_par'] ?? null;
        unset($detail['declenche_par']);
        $sujet = (int) $entree->subject_id;
        $mouvementDeStock = (string) $entree->subject_type === (new Stock())->getMorphClass();

        // Les prix d'achat ne sont pas montrés à qui ne les voit pas ailleurs.
        if ($mouvementDeStock && ! $prix) {
            $detail = array_diff_key($detail, array_flip(self::PRIX_ACHAT));
        }

        $objet = match (true) {
            $famille === self::TRAVAUX => ['type' => 'situation', 'id' => $sujet, 'numero' => $numeros['situation'][$sujet] ?? ($detail['numero'] ?? null)],
            $famille === self::FACTURATION => ['type' => 'facture', 'id' => $sujet, 'numero' => $numeros['facture'][$sujet] ?? ($detail['numero'] ?? null)],
            $famille === self::ACHATS && $mouvementDeStock => ['type' => 'stock', 'id' => $sujet, 'numero' => null],
            $famille === self::ACHATS => ['type' => 'commande', 'id' => $sujet, 'numero' => $numeros['commande'][$sujet] ?? null],
            $famille === self::PLANNING => ['type' => 'intervention', 'id' => $sujet, 'numero' => null],
            $famille === self::OUTILLAGE => ['type' => 'outil', 'id' => $sujet, 'numero' => $numeros['outil'][$sujet] ?? null],
            default => ['type' => 'chantier', 'id' => (int) $chantier->getKey(), 'numero' => $chantier->numero],
        };

        return [
            'id' => (int) $entree->getKey(),
            // Une clé unique pour chaque ligne, qu'elle vienne du journal ou d'un résumé.
            'cle' => 'journal-'.$entree->getKey(),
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

    /**
     * La ligne des heures pointées un jour donné : un résumé, sans nommer personne.
     *
     * @param Chantier $chantier
     * @param string $jour AAAA-MM-JJ.
     * @param int $personnes
     * @param int $minutes
     * @return array<string, mixed>
     */
    private static function lignePointages(Chantier $chantier, string $jour, int $personnes, int $minutes): array
    {
        return [
            'id' => null,
            'cle' => 'pointages-'.$jour,
            // La ligne est placée à la fin de sa journée.
            'date' => Carbon::parse($jour.' 23:59:59', GestionPlanning::FUSEAU)->utc()->toIso8601String(),
            'famille' => self::POINTAGES,
            'famille_libelle' => self::FAMILLES[self::POINTAGES],
            'evenement' => 'pointages_du_jour',
            'phrase' => sprintf(
                'Pointages du %s : %s, %d h %02d.',
                Carbon::parse($jour)->format('d/m/Y'),
                $personnes === 1 ? '1 personne' : $personnes.' personnes',
                intdiv($minutes, 60),
                $minutes % 60
            ),
            // Un résumé calculé par l'application, pas une action de quelqu'un.
            'auteur' => ['type' => 'application', 'nom' => 'Application', 'regle' => null, 'declenche_par' => null],
            'objet' => ['type' => 'chantier', 'id' => (int) $chantier->getKey(), 'numero' => $chantier->numero],
            'detail' => ['jour' => $jour, 'personnes' => $personnes, 'minutes' => $minutes, 'heures' => round($minutes / 60, 2)],
        ];
    }
}
