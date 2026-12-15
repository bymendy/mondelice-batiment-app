<?php

namespace App\Services\Achats;

use App\Models\CommandeFournisseur;
use App\Models\CommandeFournisseurLigne;

/**
 * Ce que l'API dit d'une commande fournisseur : ses liens, son statut, ses
 * lignes et ses totaux (tâche 3.10, lot A1).
 *
 * Qui voit une commande voit ses prix : une commande n'est faite que de prix
 * d'achat (règle du 15 décembre 2026).
 */
final class FicheCommande
{
    /**
     * @param CommandeFournisseur $commande
     * @return array<string, mixed>
     */
    public static function pour(CommandeFournisseur $commande): array
    {
        $commande->load(['fournisseur', 'chantier', 'createur:id,name', 'lignes.fourniture']);
        $statut = (string) $commande->statut;

        return array_merge($commande->withoutRelations()->toArray(), [
            'statut_libelle' => StatutsCommande::libelle($statut),
            // Seul un brouillon se modifie et se supprime.
            'modifiable' => $statut === StatutsCommande::INITIAL,
            'fournisseur' => $commande->fournisseur === null ? null : [
                'id' => $commande->fournisseur->getKey(),
                'nom' => $commande->fournisseur->nom,
                'reference' => $commande->fournisseur->reference,
                'archive' => $commande->fournisseur->trashed(),
            ],
            'chantier' => $commande->chantier === null ? null : [
                'id' => $commande->chantier->getKey(),
                'numero' => $commande->chantier->numero,
                'titre' => $commande->chantier->titre,
                'statut' => (string) $commande->chantier->statut,
            ],
            'createur' => $commande->createur === null ? null : ['id' => $commande->createur->getKey(), 'name' => $commande->createur->name],
            'lignes' => $commande->lignes->map(fn (CommandeFournisseurLigne $ligne): array => self::ligne($ligne, $commande))->all(),
        ]);
    }

    /**
     * @param CommandeFournisseurLigne $ligne
     * @param CommandeFournisseur $commande
     * @return array<string, mixed>
     */
    public static function ligne(CommandeFournisseurLigne $ligne, CommandeFournisseur $commande): array
    {
        $fourniture = $ligne->fourniture_id === null ? null : $ligne->fourniture;

        return array_merge($ligne->withoutRelations()->toArray(), [
            'origine' => $ligne->fourniture_id === null ? 'libre' : 'base',
            // La fourniture vient d'un autre fournisseur que celui de la commande : le prix copié est à vérifier.
            'autre_fournisseur' => $fourniture !== null && $fourniture->fournisseur_id !== null
                && (int) $fourniture->fournisseur_id !== (int) $commande->fournisseur_id,
        ]);
    }
}
