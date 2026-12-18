<?php

namespace App\Services\Situations;

use App\Models\Chantier;
use App\Models\DeductionDevis;
use App\Models\Devis;
use App\Models\LigneDevis;
use App\Models\LotDevis;
use App\Services\Bibliotheque\Arrondi;
use App\Services\Devis\CalculTotauxDevis;

/**
 * Les lignes du marché d'un chantier (tâche 3.13) : celles du devis accepté
 * et de ses avenants acceptés, chacune avec son montant HT, remises comprises.
 *
 * Le devis calcule ses remises par lot et globales par taux de TVA, pas par
 * ligne. Ici, elles sont réparties sur les lignes, au prorata : les remises
 * d'un lot sur les lignes de ce lot, les remises globales sur toutes. Puis
 * chaque taux de TVA est recalé sur le calcul du devis (`CalculTotauxDevis`,
 * seule source de vérité) : la somme des lignes d'un taux vaut exactement la
 * base HT de ce taux au devis. Une situation à 100 % donne donc le montant du
 * marché, au centime près.
 */
final class LignesMarche
{
    /**
     * @param Chantier $chantier
     * @return Devis|null Le devis accepté du chantier.
     */
    public static function devisAccepte(Chantier $chantier): ?Devis
    {
        if ($chantier->devis_id === null) {
            return null;
        }
        $devis = Devis::query()->find($chantier->devis_id);

        return $devis !== null && (string) $devis->statut === 'accepte' ? $devis : null;
    }

    /**
     * @param Chantier $chantier
     * @return list<array<string, mixed>> Une entrée par ligne : ligne_devis_id, devis_id, devis_numero, rang_avenant,
     *                                    lot_id, lot_libelle, libelle, unite, quantite, taux100, montant_cts.
     */
    public static function pour(Chantier $chantier): array
    {
        $origine = self::devisAccepte($chantier);
        if ($origine === null) {
            return [];
        }
        $avenants = Devis::query()
            ->where('devis_parent_id', $origine->getKey())
            ->where('statut', 'accepte')
            ->orderBy('rang_avenant')
            ->orderBy('id')
            ->get();

        $toutes = [];
        foreach ([$origine, ...$avenants->all()] as $devis) {
            foreach (self::duDevis($devis) as $ligne) {
                $toutes[] = $ligne;
            }
        }

        return $toutes;
    }

    /**
     * @param Devis $devis
     * @return list<array<string, mixed>>
     */
    private static function duDevis(Devis $devis): array
    {
        $lignes = LigneDevis::query()->where('devis_id', $devis->getKey())->orderBy('ordre')->orderBy('id')->get();
        if ($lignes->isEmpty()) {
            return [];
        }
        $deductions = DeductionDevis::query()->where('devis_id', $devis->getKey())->orderBy('ordre')->orderBy('id')->get();
        $lots = LotDevis::query()->where('devis_id', $devis->getKey())->pluck('libelle', 'id');

        // 1. Chaque ligne : quantité × prix unitaire, puis sa propre remise (comme le devis).
        $montants = [];
        $taux = [];
        foreach ($lignes as $ligne) {
            $brut = Arrondi::ligneEnCentimes($ligne->quantite, $ligne->prix_unitaire_ht);
            $montants[(int) $ligne->id] = $brut - self::part($brut, (int) round(((float) ($ligne->remise_pct ?? 0)) * 100), 10000);
            $taux[(int) $ligne->id] = (int) round(((float) $ligne->taux_tva) * 100);
        }

        // 2. Les remises par lot, sur les lignes du lot ; 3. les remises globales, sur toutes les lignes.
        $globales = [];
        foreach ($deductions as $deduction) {
            if ($deduction->lot_id === null) {
                $globales[] = $deduction;

                continue;
            }
            $duLot = $lignes->filter(fn (LigneDevis $l): bool => $l->lot_id !== null && (int) $l->lot_id === (int) $deduction->lot_id)->map(fn (LigneDevis $l): int => (int) $l->id)->values()->all();
            self::retirer($montants, $duLot, $deduction);
        }
        foreach ($globales as $deduction) {
            self::retirer($montants, array_keys($montants), $deduction);
        }

        // 4. Chaque taux de TVA est recalé sur le calcul du devis : l'écart d'arrondi va à la plus forte ligne du taux.
        $officiel = (new CalculTotauxDevis())->calculer($lignes, $deductions);
        foreach ($officiel['par_taux'] as $parTaux) {
            $taux100 = (int) round(((float) $parTaux['taux']) * 100);
            $ids = array_keys(array_filter($taux, fn (int $t): bool => $t === $taux100));
            if ($ids === []) {
                continue;
            }
            $ecart = (int) round(((float) $parTaux['base_ht']) * 100) - array_sum(array_map(fn (int $id): int => $montants[$id], $ids));
            if ($ecart !== 0) {
                $montants[self::pivot($montants, $ids)] += $ecart;
            }
        }

        $resultat = [];
        foreach ($lignes as $ligne) {
            $id = (int) $ligne->id;
            $resultat[] = [
                'ligne_devis_id' => $id,
                'devis_id' => (int) $devis->getKey(),
                'devis_numero' => $devis->numero,
                'rang_avenant' => $devis->rang_avenant === null ? null : (int) $devis->rang_avenant,
                'lot_id' => $ligne->lot_id === null ? null : (int) $ligne->lot_id,
                'lot_libelle' => $ligne->lot_id === null ? null : ($lots[(int) $ligne->lot_id] ?? null),
                'libelle' => $ligne->libelle,
                'unite' => $ligne->unite,
                'quantite' => (float) $ligne->quantite,
                'taux100' => $taux[$id],
                'montant_cts' => $montants[$id],
            ];
        }

        return $resultat;
    }

    /**
     * Retire une remise des lignes données, au prorata de leurs montants.
     *
     * @param array<int, int> $montants Par ligne, en centimes. Modifié.
     * @param list<int> $ids Les lignes sur lesquelles porte la remise.
     * @param DeductionDevis $deduction
     * @return void
     */
    private static function retirer(array &$montants, array $ids, DeductionDevis $deduction): void
    {
        $base = array_sum(array_map(fn (int $id): int => $montants[$id], $ids));
        $valeur100 = (int) round(((float) $deduction->valeur) * 100);
        $montant = $deduction->type === 'pourcentage' ? self::part($base, $valeur100, 10000) : $valeur100;
        // Comme au devis : une remise ne dépasse jamais sa base.
        $montant = max(0, min($montant, max($base, 0)));
        if ($montant === 0 || $base <= 0) {
            return;
        }

        $pivot = self::pivot($montants, $ids);
        $distribue = 0;
        foreach ($ids as $id) {
            if ($id === $pivot) {
                continue;
            }
            $part = self::part($montant, $montants[$id], $base);
            $montants[$id] -= $part;
            $distribue += $part;
        }
        $montants[$pivot] -= $montant - $distribue;
    }

    /**
     * @param array<int, int> $montants
     * @param list<int> $ids
     * @return int La ligne au montant le plus fort (en valeur absolue).
     */
    private static function pivot(array $montants, array $ids): int
    {
        $pivot = $ids[0];
        foreach ($ids as $id) {
            if (abs($montants[$id]) > abs($montants[$pivot])) {
                $pivot = $id;
            }
        }

        return $pivot;
    }

    /**
     * Valeur × numérateur / dénominateur, arrondie à l'entier le plus proche
     * (moitié à la hausse en valeur absolue), comme le calcul du devis.
     *
     * @param int $valeur
     * @param int $numerateur
     * @param int $denominateur Strictement positif.
     * @return int
     */
    public static function part(int $valeur, int $numerateur, int $denominateur): int
    {
        $produit = $valeur * $numerateur;
        $signe = $produit < 0 ? -1 : 1;

        return $signe * intdiv(2 * abs($produit) + $denominateur, 2 * $denominateur);
    }
}
