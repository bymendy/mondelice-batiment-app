<?php

namespace App\Services\Achats;

use App\Models\Chantier;
use App\Models\CommandeFournisseur;
use App\Models\MouvementStock;
use App\Models\ReceptionCommande;
use App\Models\ReceptionCommandeLigne;

/**
 * Achats d'un chantier : ce qui est commandé pour lui, ce qui lui a été
 * livré (lot A2), et ce qu'il a pris au stock (lot A4).
 *
 * Coût réel = reçu directement + sorties de stock − retours au stock.
 *
 * Ne comptent pas : les brouillons, les commandes annulées, les réceptions
 * annulées, et la marchandise reçue vers le stock ou hors stock. Ce qui est
 * en stock n'est compté pour le chantier que lorsqu'il en sort.
 */
final class AchatsChantier
{
    /**
     * @param Chantier $chantier
     * @return array{commandes: int, commande_ht: string, recu_ht: string, sorties_stock_ht: string, retours_stock_ht: string, cout_reel_ht: string}
     */
    public static function pour(Chantier $chantier): array
    {
        $commandes = CommandeFournisseur::query()
            ->where('chantier_id', $chantier->getKey())
            ->whereIn('statut', ['commandee', 'recue_partiellement', 'recue']);

        $recu = (float) ReceptionCommandeLigne::query()
            ->where('destination', ReceptionCommandeLigne::CHANTIER)
            ->whereIn('reception_commande_id', ReceptionCommande::query()
                ->whereNull('annulee_le')
                ->whereIn('commande_fournisseur_id', (clone $commandes)->select('id'))
                ->select('id'))
            ->sum('montant_ht');

        // Les montants des mouvements sont signés : une sortie est négative, un retour positif.
        $stock = fn (string $type): float => abs((float) MouvementStock::query()
            ->where('chantier_id', $chantier->getKey())
            ->where('type', $type)
            ->sum('montant_ht'));
        $sorties = $stock(MouvementStock::SORTIE);
        $retours = $stock(MouvementStock::RETOUR);

        return [
            'commandes' => (clone $commandes)->count(),
            'commande_ht' => number_format((float) (clone $commandes)->sum('total_ht'), 2, '.', ''),
            'recu_ht' => number_format($recu, 2, '.', ''),
            'sorties_stock_ht' => number_format($sorties, 2, '.', ''),
            'retours_stock_ht' => number_format($retours, 2, '.', ''),
            'cout_reel_ht' => number_format($recu + $sorties - $retours, 2, '.', ''),
        ];
    }
}
