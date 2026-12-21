<?php

namespace App\Services\Situations;

use App\Models\Chantier;
use App\Models\SituationLigne;
use App\Models\SituationTravaux;
use App\Models\User;
use App\Services\Planning\FichePlanning;

/**
 * Ce que l'API dit des situations de travaux (tâche 3.13).
 *
 * Une situation ne donne jamais ni prix de revient, ni marge : seulement les
 * montants de vente du devis, remises comprises.
 */
final class FicheSituation
{
    public const RELATIONS = ['chantier', 'createur:id,name', 'valideePar:id,name', 'annuleePar:id,name'];

    /**
     * @param SituationTravaux $situation Avec les relations de `RELATIONS`.
     * @param User $lecteur
     * @param bool $detail Avec les lignes.
     * @return array<string, mixed>
     */
    public static function pour(SituationTravaux $situation, User $lecteur, bool $detail = true): array
    {
        $statut = (string) $situation->statut;
        $chantier = $situation->chantier;

        $fiche = [
            'id' => $situation->getKey(),
            'chantier' => $chantier === null ? null : ['id' => $chantier->getKey(), 'numero' => $chantier->numero, 'titre' => $chantier->titre],
            'numero' => $situation->numero,
            'statut' => $statut,
            'statut_libelle' => SituationTravaux::STATUTS[$statut] ?? $statut,
            'date_situation' => $situation->date_situation->toDateString(),
            'notes' => $situation->notes,
            // Le marché : le devis accepté et ses avenants acceptés, hors taxes.
            'marche_ht' => (float) $situation->marche_ht,
            // Les travaux constatés depuis le début, ce qui l'était déjà, et la période.
            'cumul_ht' => (float) $situation->cumul_ht,
            'precedent_ht' => (float) $situation->precedent_ht,
            'periode_ht' => (float) $situation->periode_ht,
            'periode_tva' => (float) $situation->periode_tva,
            'periode_ttc' => (float) $situation->periode_ttc,
            'tva' => $situation->detail_tva ?? [],
            'avancement_pct' => (float) $situation->avancement_pct,
            'cree_par' => $situation->createur?->name,
            'validee_le' => FichePlanning::heure($situation->validee_le),
            'validee_par' => $situation->valideePar?->name,
            'annulee_le' => FichePlanning::heure($situation->annulee_le),
            'annulee_par' => $situation->annuleePar?->name,
            'annulee_motif' => $situation->annulee_motif,
            // Tâche 3.14 : la facture de cette situation, pour ceux qui voient les factures.
            'facture' => \App\Services\Factures\FicheFacture::deLaSituation($situation, $lecteur),
            'actions_possibles' => self::actions($situation, $lecteur),
        ];
        if ($detail) {
            $fiche['lignes'] = self::lignes($situation);
        }

        return $fiche;
    }

    /**
     * Ce que la fiche d'un chantier dit de ses situations.
     *
     * @param Chantier $chantier
     * @param User $lecteur
     * @return array<string, mixed>|null null : le lecteur ne voit pas les situations.
     */
    public static function duChantier(Chantier $chantier, User $lecteur): ?array
    {
        if (! $lecteur->can('situations_travaux.voir')) {
            return null;
        }
        $derniere = GestionSituations::derniereValidee((int) $chantier->getKey());
        $duChantier = SituationTravaux::query()->where('chantier_id', $chantier->getKey());

        return [
            'validees' => (int) (clone $duChantier)->where('statut', SituationTravaux::VALIDEE)->count(),
            'en_preparation' => (clone $duChantier)->where('statut', SituationTravaux::EN_PREPARATION)->exists(),
            'derniere' => $derniere === null ? null : ['id' => $derniere->getKey(), 'numero' => $derniere->numero, 'date_situation' => $derniere->date_situation->toDateString()],
            // Les travaux constatés par les situations validées, et l'avancement du marché.
            'cumul_ht' => $derniere === null ? 0.0 : (float) $derniere->cumul_ht,
            'marche_ht' => $derniere === null ? null : (float) $derniere->marche_ht,
            'avancement_pct' => $derniere === null ? 0.0 : (float) $derniere->avancement_pct,
        ];
    }

    /**
     * Les lignes d'une situation, dans l'ordre du marché.
     *
     * @param SituationTravaux $situation
     * @return list<array<string, mixed>>
     */
    private static function lignes(SituationTravaux $situation): array
    {
        $chantier = $situation->chantier;
        $marche = $chantier === null ? collect() : collect(LignesMarche::pour($chantier))->keyBy('ligne_devis_id');
        $rang = array_flip($marche->keys()->all());

        return SituationLigne::query()
            ->where('situation_id', $situation->getKey())
            ->get()
            ->sortBy(fn (SituationLigne $l): int => $rang[(int) $l->ligne_devis_id] ?? PHP_INT_MAX)
            ->map(function (SituationLigne $ligne) use ($marche): array {
                $m = $marche[(int) $ligne->ligne_devis_id] ?? null;

                return [
                    'ligne_devis_id' => (int) $ligne->ligne_devis_id,
                    'devis' => ['id' => (int) $ligne->devis_id, 'numero' => $m['devis_numero'] ?? null, 'rang_avenant' => $m['rang_avenant'] ?? null],
                    'lot' => ($m['lot_id'] ?? null) === null ? null : ['id' => $m['lot_id'], 'libelle' => $m['lot_libelle']],
                    'libelle' => $m['libelle'] ?? null,
                    'unite' => $m['unite'] ?? null,
                    'quantite' => $m['quantite'] ?? null,
                    'taux_tva' => (float) $ligne->taux_tva,
                    // Le montant de la ligne au devis, remises comprises.
                    'montant_ht' => (float) $ligne->montant_ligne,
                    'pourcentage_precedent' => (float) $ligne->pourcentage_precedent,
                    'pourcentage' => (float) $ligne->pourcentage,
                    'montant_precedent' => (float) $ligne->montant_precedent,
                    'montant_cumul' => (float) $ligne->montant_cumul,
                    'montant_periode' => round(((float) $ligne->montant_cumul) - ((float) $ligne->montant_precedent), 2),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param SituationTravaux $situation
     * @param User $lecteur
     * @return list<string> Ce que le lecteur peut faire maintenant.
     */
    private static function actions(SituationTravaux $situation, User $lecteur): array
    {
        $statut = (string) $situation->statut;
        $modifie = $lecteur->can('situations_travaux.modifier');

        if ($statut === SituationTravaux::EN_PREPARATION) {
            return array_values(array_filter([
                $modifie ? 'modifier' : null,
                $modifie ? 'valider' : null,
                $lecteur->can('situations_travaux.supprimer') ? 'supprimer' : null,
            ]));
        }
        if ($statut === SituationTravaux::VALIDEE && $modifie) {
            $derniere = GestionSituations::derniereValidee((int) $situation->chantier_id);

            return $derniere !== null && (int) $derniere->getKey() === (int) $situation->getKey() ? ['annuler'] : [];
        }

        return [];
    }
}
