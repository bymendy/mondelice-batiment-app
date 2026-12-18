<?php

namespace App\Services\Planning;

use App\Models\Conge;
use App\Models\Intervention;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Ce que l'API dit des congés (tâche 3.11, lot PL2).
 *
 *  - La fiche complète (type, commentaire, décision) n'est donnée qu'à la
 *    personne concernée et aux valideurs.
 *  - Une absence, pour le planning, ne dit que « absent » : la personne et
 *    la période, jamais le type ni le commentaire.
 */
final class FicheConge
{
    /**
     * La fiche complète d'une demande.
     *
     * @param Conge $conge Avec ses relations `utilisateur`, `saisiPar`, `decidePar`.
     * @param User $lecteur La personne concernée, ou un valideur.
     * @return array<string, mixed>
     */
    public static function pour(Conge $conge, User $lecteur): array
    {
        $statut = (string) $conge->statut;
        $personne = $conge->utilisateur;
        $saisie = $conge->saisiPar;
        $valideur = GestionConges::estValideur($lecteur);

        return [
            'id' => $conge->getKey(),
            'utilisateur' => $personne === null ? null : ['id' => $personne->getKey(), 'name' => $personne->name],
            'type' => $conge->type,
            'type_libelle' => Conge::TYPES[(string) $conge->type] ?? $conge->type,
            'premier_jour' => $conge->premier_jour->toDateString(),
            'dernier_jour' => $conge->dernier_jour->toDateString(),
            'debut_apres_midi' => (bool) $conge->debut_apres_midi,
            'fin_matin' => (bool) $conge->fin_matin,
            // Les instants exacts de l'absence, à l'heure de Paris : une demi-journée se coupe à l'heure réglée le jour de la demande.
            'absent_du' => FichePlanning::heure($conge->debut_le),
            'absent_au' => FichePlanning::heure($conge->fin_le),
            // Jours de calendrier, demi-journées comprises. Ce n'est pas un décompte de jours ouvrés.
            'jours' => $conge->jours(),
            'commentaire' => $conge->commentaire,
            'statut' => $statut,
            'statut_libelle' => Conge::STATUTS[$statut] ?? $statut,
            // Qui a saisi la demande, quand ce n'est pas la personne elle-même.
            'saisi_par' => $saisie === null || (int) $saisie->getKey() === (int) $conge->utilisateur_id ? null : ['id' => $saisie->getKey(), 'name' => $saisie->name],
            'decide_par' => $conge->decidePar?->name,
            'decide_le' => FichePlanning::heure($conge->decide_le),
            'validation_directe' => (bool) $conge->validation_directe,
            'refus_motif' => $conge->refus_motif,
            'annulation_demandee' => $conge->annulation_demandee_le !== null,
            'annulee_motif' => $conge->annulee_motif,
            // Pour un valideur : les interventions de la personne pendant ce congé (en attente ou validé).
            'interventions' => $valideur && in_array($statut, Conge::ACTIVES, true)
                ? self::interventions(GestionConges::interventionsPendant($conge))
                : null,
            'actions_possibles' => self::actions($conge, $lecteur),
            'cree_le' => FichePlanning::heure($conge->created_at),
        ];
    }

    /**
     * Une absence, pour le planning : « absent », sans type ni commentaire.
     *
     * @param Conge $conge Avec sa relation `utilisateur`.
     * @return array<string, mixed>
     */
    public static function absence(Conge $conge): array
    {
        return [
            'utilisateur' => $conge->utilisateur === null ? null : ['id' => $conge->utilisateur->getKey(), 'name' => $conge->utilisateur->name],
            'premier_jour' => $conge->premier_jour->toDateString(),
            'dernier_jour' => $conge->dernier_jour->toDateString(),
            'debut_apres_midi' => (bool) $conge->debut_apres_midi,
            'fin_matin' => (bool) $conge->fin_matin,
            'absent_du' => FichePlanning::heure($conge->debut_le),
            'absent_au' => FichePlanning::heure($conge->fin_le),
        ];
    }

    /**
     * Les absences (congés validés) qui touchent une période, dans le
     * périmètre du lecteur : celles de tous pour qui voit tout le planning
     * ou décide des congés ; les siennes sinon.
     *
     * @param User $lecteur
     * @param Carbon $debut Dans le fuseau de l'application.
     * @param Carbon $fin Dans le fuseau de l'application.
     * @param int|null $personne Filtre, pour qui voit tout.
     * @return list<array<string, mixed>>
     */
    public static function absences(User $lecteur, Carbon $debut, Carbon $fin, ?int $personne = null): array
    {
        $tout = FichePlanning::voitTout($lecteur) || GestionConges::estValideur($lecteur);

        return Conge::query()
            ->with('utilisateur:id,name')
            ->where('statut', Conge::VALIDEE)
            ->where('debut_le', '<', $fin)
            ->where('fin_le', '>', $debut)
            ->when(! $tout, fn ($q) => $q->where('utilisateur_id', $lecteur->getKey()))
            ->when($tout && $personne !== null, fn ($q) => $q->where('utilisateur_id', $personne))
            ->orderBy('debut_le')
            ->orderBy('id')
            ->limit(2000)
            ->get()
            ->map(fn (Conge $conge): array => self::absence($conge))
            ->all();
    }

    /**
     * @param Collection<int, Intervention> $interventions Avec leur relation `chantier`.
     * @return list<array<string, mixed>>
     */
    public static function interventions(Collection $interventions): array
    {
        return $interventions->map(fn (Intervention $i): array => [
            'id' => $i->getKey(),
            'chantier' => $i->chantier === null ? null : ['id' => $i->chantier->getKey(), 'numero' => $i->chantier->numero, 'titre' => $i->chantier->titre],
            'debut_le' => FichePlanning::heure($i->debut_le),
            'fin_le' => FichePlanning::heure($i->fin_le),
        ])->values()->all();
    }

    /**
     * @param Conge $conge
     * @param User $lecteur
     * @return list<string> Ce que le lecteur peut faire maintenant.
     */
    private static function actions(Conge $conge, User $lecteur): array
    {
        $statut = (string) $conge->statut;
        $leSien = (int) $lecteur->getKey() === (int) $conge->utilisateur_id;
        $decideur = GestionConges::peutDecider($lecteur, $conge);
        $demandee = $conge->annulation_demandee_le !== null;

        if ($statut === Conge::EN_ATTENTE) {
            return array_values(array_filter([
                $decideur ? 'valider' : null,
                $decideur ? 'refuser' : null,
                $leSien || $decideur || (int) $conge->saisi_par === (int) $lecteur->getKey() ? 'annuler' : null,
            ]));
        }
        if ($statut === Conge::VALIDEE) {
            return array_values(array_filter([
                $decideur ? 'annuler' : null,
                $decideur && $demandee ? 'repondre_annulation' : null,
                ! $decideur && $leSien && ! $demandee && $conge->debut_le->greaterThan(now()) ? 'demander_annulation' : null,
            ]));
        }

        return [];
    }
}
