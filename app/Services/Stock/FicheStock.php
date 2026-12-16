<?php

namespace App\Services\Stock;

use App\Models\Fourniture;
use App\Models\MouvementStock;
use App\Models\Stock;

/**
 * Ce que l'API dit du stock (tâche 3.10, lot A4) : un article en stock, et
 * un mouvement.
 *
 * Les coûts et les valeurs ne sont donnés qu'à ceux qui ont le droit de voir
 * les prix d'achat (`bibliotheque.voir_prix_achat`). Les autres voient les
 * quantités ; les champs de prix valent alors `null`.
 */
final class FicheStock
{
    /**
     * @param Fourniture $fourniture
     * @param Stock|null $stock Rien si la fourniture n'a jamais eu de mouvement.
     * @param bool $prix L'utilisateur voit-il les prix d'achat ?
     * @return array<string, mixed>
     */
    public static function article(Fourniture $fourniture, ?Stock $stock, bool $prix): array
    {
        $fournisseur = $fourniture->fournisseur;

        return [
            'fourniture_id' => $fourniture->getKey(),
            'designation' => $fourniture->designation,
            'reference' => $fourniture->reference,
            'unite' => $fourniture->unite,
            // Une fourniture archivée peut encore sortir du stock, mais ne peut plus y entrer.
            'archivee' => $fourniture->trashed(),
            'fournisseur' => $fournisseur === null ? null : ['id' => $fournisseur->getKey(), 'nom' => $fournisseur->nom],
            'quantite' => self::quantite((float) ($stock?->quantite ?? 0)),
            'cout_moyen_ht' => $prix ? number_format((float) ($stock?->cout_moyen_ht ?? 0), 4, '.', '') : null,
            'valeur_ht' => $prix ? number_format($stock?->valeur() ?? 0.0, 2, '.', '') : null,
        ];
    }

    /**
     * @param MouvementStock $mouvement Avec ses relations `chantier`, `auteur` et `ligneRecue.reception.commande`.
     * @param bool $prix L'utilisateur voit-il les prix d'achat ?
     * @return array<string, mixed>
     */
    public static function mouvement(MouvementStock $mouvement, bool $prix): array
    {
        $chantier = $mouvement->chantier;
        $commande = $mouvement->ligneRecue?->reception?->commande;

        return [
            'id' => $mouvement->getKey(),
            'fourniture_id' => $mouvement->fourniture_id,
            'type' => $mouvement->type,
            'type_libelle' => MouvementStock::LIBELLES[$mouvement->type] ?? $mouvement->type,
            'origine' => $mouvement->origine,
            'date' => $mouvement->date_mouvement?->toDateString(),
            // Signée : positive quand le stock augmente, négative quand il baisse.
            'quantite' => self::quantite((float) $mouvement->quantite),
            'quantite_apres' => self::quantite((float) $mouvement->quantite_apres),
            'cout_unitaire_ht' => $prix ? number_format((float) $mouvement->cout_unitaire_ht, 4, '.', '') : null,
            'montant_ht' => $prix ? number_format((float) $mouvement->montant_ht, 2, '.', '') : null,
            'cout_moyen_apres' => $prix ? number_format((float) $mouvement->cout_moyen_apres, 4, '.', '') : null,
            'chantier' => $chantier === null ? null : ['id' => $chantier->getKey(), 'numero' => $chantier->numero, 'titre' => $chantier->titre],
            'commande' => $commande === null ? null : ['id' => $commande->getKey(), 'numero' => $commande->numero],
            'motif' => $mouvement->motif,
            'auteur' => $mouvement->auteur?->name,
            'cree_le' => $mouvement->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param float $valeur
     * @return string Quantité à quatre décimales, comme dans le reste de l'API.
     */
    public static function quantite(float $valeur): string
    {
        return number_format($valeur, 4, '.', '');
    }
}
