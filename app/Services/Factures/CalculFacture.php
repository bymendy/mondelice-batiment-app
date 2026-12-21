<?php

namespace App\Services\Factures;

use App\Models\Chantier;
use App\Models\Facture;
use App\Models\SituationLigne;
use App\Models\SituationTravaux;
use App\Services\Situations\GestionSituations;
use App\Services\Situations\LignesMarche;

/**
 * Les montants d'une facture (tâche 3.14, lot A). Tout se calcule en
 * centimes, par taux de TVA.
 *
 *  - Facture d'acompte : le pourcentage d'acompte, appliqué à la base HT et
 *    à la TVA de chaque taux du devis d'origine.
 *  - Facture de situation : les travaux de la période, moins l'acompte au
 *    prorata. L'acompte déduit suit l'avancement des lignes du devis
 *    d'origine : acompte × cumul ÷ marché, moins ce qui était déjà déduit à
 *    la situation précédente. À 100 %, tout l'acompte est déduit, au centime
 *    près, sans calcul de solde à part.
 *
 * Les avenants n'ont pas d'acompte : leurs travaux sont facturés en entier.
 */
final class CalculFacture
{
    /**
     * L'acompte d'un chantier : le devis d'origine, par taux de TVA.
     *
     * @param Chantier $chantier Avec un devis accepté.
     * @param int $pct100 Le pourcentage d'acompte, en centièmes de pour cent.
     * @return array<int, array{ht: int, tva: int}> Par taux (en centièmes de pour cent), du plus fort au plus faible.
     */
    public static function acompte(Chantier $chantier, int $pct100): array
    {
        $bases = [];
        foreach (LignesMarche::pour($chantier) as $ligne) {
            if ((int) $ligne['devis_id'] === (int) $chantier->devis_id) {
                $bases[$ligne['taux100']] = ($bases[$ligne['taux100']] ?? 0) + $ligne['montant_cts'];
            }
        }
        krsort($bases);

        $parTaux = [];
        foreach ($bases as $taux100 => $base) {
            // La TVA du devis : sur la base de chaque taux. L'acompte en prend le pourcentage.
            $tva = LignesMarche::part($base, $taux100, 10000);
            $parTaux[$taux100] = ['ht' => LignesMarche::part($base, $pct100, 10000), 'tva' => LignesMarche::part($tva, $pct100, 10000)];
        }

        return $parTaux;
    }

    /**
     * Une facture de situation : les travaux de la période et l'acompte déduit, par taux de TVA.
     *
     * @param SituationTravaux $situation Validée.
     * @param int $devisOrigine Le devis d'origine du chantier.
     * @param Facture|null $acompte La facture d'acompte émise, s'il y en a une.
     * @return array<int, array{travaux_ht: int, travaux_tva: int, deduit_ht: int, deduit_tva: int}> Par taux, du plus fort au plus faible.
     */
    public static function situation(SituationTravaux $situation, int $devisOrigine, ?Facture $acompte): array
    {
        $parTaux = [];
        foreach ($situation->detail_tva ?? [] as $t) {
            $parTaux[GestionSituations::pct100($t['taux'])] = [
                'travaux_ht' => GestionSituations::cts($t['base_ht']), 'travaux_tva' => GestionSituations::cts($t['tva']), 'deduit_ht' => 0, 'deduit_tva' => 0,
            ];
        }

        if ($acompte !== null) {
            // L'avancement des lignes du devis d'origine, par taux : marché, cumul, cumul précédent.
            $avancement = [];
            foreach (SituationLigne::query()->where('situation_id', $situation->getKey())->where('devis_id', $devisOrigine)->get() as $ligne) {
                $taux100 = GestionSituations::pct100($ligne->taux_tva);
                $avancement[$taux100] ??= [0, 0, 0];
                $avancement[$taux100][0] += GestionSituations::cts($ligne->montant_ligne);
                $avancement[$taux100][1] += GestionSituations::cts($ligne->montant_cumul);
                $avancement[$taux100][2] += GestionSituations::cts($ligne->montant_precedent);
            }
            foreach ($acompte->detail_tva ?? [] as $t) {
                $taux100 = GestionSituations::pct100($t['taux']);
                [$marche, $cumul, $precedent] = $avancement[$taux100] ?? [0, 0, 0];
                $parTaux[$taux100] ??= ['travaux_ht' => 0, 'travaux_tva' => 0, 'deduit_ht' => 0, 'deduit_tva' => 0];
                foreach (['ht' => 'base_ht', 'tva' => 'tva'] as $cle => $source) {
                    $total = GestionSituations::cts($t[$source]);
                    $parTaux[$taux100]['deduit_' . $cle] = self::prorata($total, $cumul, $marche) - self::prorata($total, $precedent, $marche);
                }
            }
        }
        krsort($parTaux);

        return $parTaux;
    }

    /**
     * La part d'un montant acquise à un avancement donné.
     *
     * @param int $total Le montant entier, en centimes.
     * @param int $avance Les travaux constatés, en centimes.
     * @param int $marche Le marché, en centimes.
     * @return int
     */
    public static function prorata(int $total, int $avance, int $marche): int
    {
        if ($avance === $marche) {
            return $total;
        }

        return $marche > 0 ? LignesMarche::part($total, $avance, $marche) : 0;
    }
}
