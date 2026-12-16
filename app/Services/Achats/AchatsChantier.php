<?php

namespace App\Services\Achats;

use App\Models\Chantier;
use App\Models\CommandeFournisseur;
use App\Models\ReceptionCommande;
use App\Models\ReceptionCommandeLigne;

/**
 * Achats d'un chantier (tâche 3.10, lot A2) : ce qui est commandé pour lui,
 * et ce qui lui a été livré. Le montant reçu est son coût réel d'achats, au
 * prix des commandes.
 *
 * Ne comptent pas : les brouillons, les commandes annulées, les réceptions
 * annulées, et la marchandise reçue vers le stock (elle ira au chantier par
 * une sortie de stock, lot A4).
 */
final class AchatsChantier
{
    /**
     * @param Chantier $chantier
     * @return array{commandes: int, commande_ht: string, recu_ht: string}
     */
    public static function pour(Chantier $chantier): array
    {
        $commandes = CommandeFournisseur::query()
            ->where('chantier_id', $chantier->getKey())
            ->whereIn('statut', ['commandee', 'recue_partiellement', 'recue']);

        $recu = ReceptionCommandeLigne::query()
            ->where('destination', ReceptionCommandeLigne::CHANTIER)
            ->whereIn('reception_commande_id', ReceptionCommande::query()
                ->whereNull('annulee_le')
                ->whereIn('commande_fournisseur_id', (clone $commandes)->select('id'))
                ->select('id'))
            ->sum('montant_ht');

        return [
            'commandes' => (clone $commandes)->count(),
            'commande_ht' => number_format((float) (clone $commandes)->sum('total_ht'), 2, '.', ''),
            'recu_ht' => number_format((float) $recu, 2, '.', ''),
        ];
    }
}
