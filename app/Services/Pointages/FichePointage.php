<?php

namespace App\Services\Pointages;

use App\Models\Chantier;
use App\Models\Pointage;
use App\Models\User;
use App\Services\Planning\FichePlanning;
use App\Services\Planning\GestionPlanning;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ce que l'API dit des pointages (tâche 3.12).
 *
 * Du chantier, un pointage ne donne que le numéro et le titre : les
 * Ressources Humaines voient les heures de tous, pas le détail des chantiers.
 */
final class FichePointage
{
    public const RELATIONS = ['utilisateur:id,name', 'chantier', 'saisiPar:id,name', 'closPar:id,name', 'remplace:id,remplace_par_id'];

    /**
     * @param Pointage $pointage Avec les relations de `RELATIONS`.
     * @param User $lecteur
     * @return array<string, mixed>
     */
    public static function pour(Pointage $pointage, User $lecteur): array
    {
        $statut = (string) $pointage->statut;
        $personne = $pointage->utilisateur;
        $chantier = $pointage->chantier;
        $saisie = $pointage->saisiPar;
        $paris = GestionPlanning::FUSEAU;

        return [
            'id' => $pointage->getKey(),
            'utilisateur' => $personne === null ? null : ['id' => $personne->getKey(), 'name' => $personne->name],
            'chantier' => $chantier === null ? null : ['id' => $chantier->getKey(), 'numero' => $chantier->numero, 'titre' => $chantier->titre],
            'intervention_id' => $pointage->intervention_id,
            'jour' => $pointage->jour->toDateString(),
            // Les heures, à l'heure de Paris.
            'debut' => $pointage->debut_le->copy()->setTimezone($paris)->format('H:i'),
            'fin' => $pointage->fin_le->copy()->setTimezone($paris)->format('H:i'),
            'debut_le' => FichePlanning::heure($pointage->debut_le),
            'fin_le' => FichePlanning::heure($pointage->fin_le),
            'pause_minutes' => (int) $pointage->pause_minutes,
            // Temps travaillé : la fin moins le début, moins la pause.
            'duree_minutes' => (int) $pointage->duree_minutes,
            'duree_heures' => round(((int) $pointage->duree_minutes) / 60, 2),
            'note' => $pointage->note,
            'statut' => $statut,
            'statut_libelle' => Pointage::STATUTS[$statut] ?? $statut,
            // Les deux signalements : plus de 10 heures dans la journée ; pointé pendant un congé validé.
            'signale_longue_journee' => (bool) $pointage->signale_longue_journee,
            'pendant_conge' => (bool) $pointage->pendant_conge,
            // Qui a saisi, quand ce n'est pas la personne elle-même.
            'saisi_par' => $saisie === null || (int) $saisie->getKey() === (int) $pointage->utilisateur_id ? null : ['id' => $saisie->getKey(), 'name' => $saisie->name],
            // Une correction : ce pointage est remplacé par un autre, ou il en remplace un.
            'remplace_par_id' => $pointage->remplace_par_id,
            'remplace_id' => $pointage->remplace?->getKey(),
            'clos_le' => FichePlanning::heure($pointage->clos_le),
            'clos_par' => $pointage->closPar?->name,
            'clos_motif' => $pointage->clos_motif,
            'actions_possibles' => self::actions($pointage, $lecteur),
            'cree_le' => FichePlanning::heure($pointage->created_at),
        ];
    }

    /**
     * Les totaux d'heures des pointages actifs d'une sélection.
     *
     * @param Builder<Pointage> $selection Sans tri.
     * @return array{minutes: int, heures: float, par_personne: list<array<string, mixed>>, par_chantier: list<array<string, mixed>>}
     */
    public static function totaux(Builder $selection): array
    {
        $actifs = (clone $selection)->where('statut', Pointage::ACTIF);
        $parPersonne = (clone $actifs)->toBase()->selectRaw('utilisateur_id, SUM(duree_minutes) AS minutes')->groupBy('utilisateur_id')->get();
        $parChantier = (clone $actifs)->toBase()->selectRaw('chantier_id, SUM(duree_minutes) AS minutes')->groupBy('chantier_id')->get();
        $noms = User::query()->whereIn('id', $parPersonne->pluck('utilisateur_id'))->pluck('name', 'id');
        $chantiers = Chantier::query()->withTrashed()->whereIn('id', $parChantier->pluck('chantier_id'))->get(['id', 'numero', 'titre'])->keyBy('id');
        $minutes = (int) $parPersonne->sum(fn ($ligne): int => (int) $ligne->minutes);

        return [
            'minutes' => $minutes,
            'heures' => round($minutes / 60, 2),
            'par_personne' => $parPersonne
                ->map(fn ($ligne): array => [
                    'utilisateur' => ['id' => (int) $ligne->utilisateur_id, 'name' => $noms[(int) $ligne->utilisateur_id] ?? null],
                    'minutes' => (int) $ligne->minutes,
                ])
                ->sortBy(fn (array $ligne): string => sprintf('%s %010d', (string) $ligne['utilisateur']['name'], $ligne['utilisateur']['id']))
                ->values()->all(),
            'par_chantier' => $parChantier
                ->map(fn ($ligne): array => [
                    'chantier' => [
                        'id' => (int) $ligne->chantier_id,
                        'numero' => $chantiers[(int) $ligne->chantier_id]->numero ?? null,
                        'titre' => $chantiers[(int) $ligne->chantier_id]->titre ?? null,
                    ],
                    'minutes' => (int) $ligne->minutes,
                ])
                ->sortBy(fn (array $ligne): string => sprintf('%s %010d', (string) $ligne['chantier']['numero'], $ligne['chantier']['id']))
                ->values()->all(),
        ];
    }

    /**
     * Les heures pointées sur un chantier, pour sa fiche.
     *
     * @param Chantier $chantier
     * @param User $lecteur
     * @return array{minutes: int, heures: float, personnes: int}|null null : le lecteur ne voit pas ces pointages.
     */
    public static function duChantier(Chantier $chantier, User $lecteur): ?array
    {
        if (! $lecteur->can('pointages.voir')) {
            return null;
        }
        $perimetre = GestionPointages::perimetre($lecteur);
        if ($perimetre === 'le_sien' || ($perimetre === 'equipe' && (int) $chantier->responsable_id !== (int) $lecteur->getKey())) {
            return null;
        }
        $actifs = Pointage::query()->where('chantier_id', $chantier->getKey())->where('statut', Pointage::ACTIF);
        $minutes = (int) (clone $actifs)->sum('duree_minutes');

        return [
            'minutes' => $minutes,
            'heures' => round($minutes / 60, 2),
            'personnes' => (int) (clone $actifs)->distinct()->count('utilisateur_id'),
        ];
    }

    /**
     * @param Pointage $pointage
     * @param User $lecteur
     * @return list<string> Ce que le lecteur peut faire maintenant.
     */
    private static function actions(Pointage $pointage, User $lecteur): array
    {
        if ((string) $pointage->statut !== Pointage::ACTIF) {
            return [];
        }

        return array_values(array_filter([
            GestionPointages::peutCorriger($lecteur) ? 'corriger' : null,
            GestionPointages::peutAnnulerPourTous($lecteur) || GestionPointages::annulableParSonAuteur($pointage, $lecteur) === true ? 'annuler' : null,
        ]));
    }
}
