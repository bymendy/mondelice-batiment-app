<?php

namespace App\Services\Achats;

use App\Models\CommandeFournisseur;
use App\Models\CommandeFournisseurLigne;
use App\Models\ReceptionCommande;
use App\Models\ReceptionCommandeLigne;
use App\Models\User;

/**
 * Ce que l'API dit d'une commande fournisseur : ses liens, son statut, ses
 * lignes, ses totaux (lot A1), puis ses réceptions, ce qui reste à recevoir
 * et les actions possibles (lot A2).
 *
 * Qui voit une commande voit ses prix : une commande n'est faite que de prix
 * d'achat (règle du 15 décembre 2026).
 */
final class FicheCommande
{
    /**
     * @param CommandeFournisseur $commande
     * @param User|null $utilisateur Par défaut, la personne connectée.
     * @return array<string, mixed>
     */
    public static function pour(CommandeFournisseur $commande, ?User $utilisateur = null): array
    {
        $utilisateur ??= request()->user();
        $commande->load(['fournisseur', 'chantier', 'createur:id,name', 'lignes.fourniture', 'receptions.lignes', 'receptions.createur:id,name']);
        $statut = (string) $commande->statut;
        $actives = $commande->receptions->reject(fn (ReceptionCommande $r): bool => $r->estAnnulee());
        $recues = $actives->flatMap(fn (ReceptionCommande $r) => $r->lignes);

        return array_merge($commande->withoutRelations()->toArray(), [
            'statut_libelle' => StatutsCommande::libelle($statut),
            // Seul un brouillon se modifie et se supprime.
            'modifiable' => $statut === StatutsCommande::INITIAL,
            // Lot A2 : ce que l'utilisateur peut faire ensuite, s'il a le droit de modifier.
            'actions_possibles' => $utilisateur !== null && $utilisateur->can('commandes_fournisseur.modifier') ? CycleCommande::actions($commande) : [],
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
            // Lot A2 : montants reçus, au prix de la commande (réceptions non annulées).
            'recu_ht' => number_format((float) $recues->sum(fn (ReceptionCommandeLigne $l): float => (float) $l->montant_ht), 2, '.', ''),
            'recu_chantier_ht' => number_format((float) $recues->where('destination', ReceptionCommandeLigne::CHANTIER)
                ->sum(fn (ReceptionCommandeLigne $l): float => (float) $l->montant_ht), 2, '.', ''),
            'recu_stock_ht' => number_format((float) $recues->where('destination', ReceptionCommandeLigne::STOCK)
                ->sum(fn (ReceptionCommandeLigne $l): float => (float) $l->montant_ht), 2, '.', ''),
            // Lot A4 : reçu sans aller ni au chantier ni au stock (commande sans chantier, ligne libre).
            'recu_hors_stock_ht' => number_format((float) $recues->where('destination', ReceptionCommandeLigne::HORS_STOCK)
                ->sum(fn (ReceptionCommandeLigne $l): float => (float) $l->montant_ht), 2, '.', ''),
            'receptions' => $commande->receptions->map(fn (ReceptionCommande $r): array => self::reception($r))->all(),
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
            // Lot A2 : commandé, moins reçu, moins abandonné.
            'quantite_restante' => number_format($ligne->restant(), 4, '.', ''),
            // Lot A4 : seule une fourniture de la Base, non archivée, peut être reçue vers le stock.
            'stockable' => $fourniture !== null && ! $fourniture->trashed(),
        ]);
    }

    /**
     * @param ReceptionCommande $reception
     * @return array<string, mixed>
     */
    public static function reception(ReceptionCommande $reception): array
    {
        return [
            'id' => $reception->getKey(),
            'recue_le' => $reception->recue_le?->toDateString(),
            'bon_livraison' => $reception->bon_livraison,
            'notes' => $reception->notes,
            'auteur' => $reception->createur?->name,
            'annulee' => $reception->estAnnulee(),
            'annulee_le' => $reception->annulee_le?->toIso8601String(),
            'annulee_motif' => $reception->annulee_motif,
            'montant_ht' => number_format((float) $reception->lignes->sum(fn (ReceptionCommandeLigne $l): float => (float) $l->montant_ht), 2, '.', ''),
            'lignes' => $reception->lignes->map(fn (ReceptionCommandeLigne $l): array => [
                'ligne_id' => $l->commande_fournisseur_ligne_id,
                'quantite' => (string) $l->quantite,
                'destination' => $l->destination,
                'montant_ht' => (string) $l->montant_ht,
            ])->all(),
        ];
    }
}
