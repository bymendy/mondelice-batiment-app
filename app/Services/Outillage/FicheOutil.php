<?php

namespace App\Services\Outillage;

use App\Models\Chantier;
use App\Models\Outil;
use App\Models\OutilEvenement;
use App\Models\User;
use App\Services\Devis\AutomatisationsDevis;

/**
 * Ce que l'API dit d'un outil (tâche 3.10, lot A5) : sa fiche, où il est,
 * son état, son prochain contrôle, son historique et les événements
 * possibles.
 *
 * Le prix d'achat n'est donné qu'à ceux qui ont le droit de voir les prix
 * d'achat (`bibliotheque.voir_prix_achat`) ; sinon il vaut `null`.
 */
final class FicheOutil
{
    /**
     * La fiche complète, avec l'historique.
     *
     * @param Outil $outil
     * @param User|null $utilisateur
     * @return array<string, mixed>
     */
    public static function pour(Outil $outil, ?User $utilisateur): array
    {
        $outil->load(['chantier', 'detenteur:id,name', 'fournisseur', 'ligneCommande.commande', 'createur:id,name', 'evenements.chantier', 'evenements.detenteur:id,name', 'evenements.auteur:id,name']);
        $fournisseur = $outil->fournisseur;
        $commande = $outil->ligneCommande?->commande;

        return array_merge(self::resume($outil, $utilisateur), [
            'notes' => $outil->notes,
            'fournisseur' => $fournisseur === null ? null : ['id' => $fournisseur->getKey(), 'nom' => $fournisseur->nom],
            // La commande d'où vient la fiche, si elle a été créée depuis une ligne reçue.
            'commande' => $commande === null ? null : ['id' => $commande->getKey(), 'numero' => $commande->numero],
            'createur' => $outil->createur === null ? null : ['id' => $outil->createur->getKey(), 'name' => $outil->createur->name],
            // Ce que l'utilisateur peut faire ensuite, s'il a le droit de gérer l'outillage.
            'actions_possibles' => DroitsOutillage::gere($utilisateur) ? GestionOutils::actions($outil) : [],
            // Seul un outil sans historique se supprime ; sinon, on le met au rebut.
            'supprimable' => $outil->evenements->isEmpty(),
            'historique' => $outil->evenements->map(fn (OutilEvenement $e): array => [
                'id' => $e->getKey(),
                'type' => $e->type,
                'type_libelle' => OutilEvenement::TYPES[$e->type] ?? $e->type,
                'date' => $e->date_evenement?->toDateString(),
                'etat_avant' => $e->etat_avant,
                'etat_apres' => $e->etat_apres,
                'place_avant' => $e->place_avant,
                'place_apres' => $e->place_apres,
                'chantier' => $e->chantier === null ? null : ['id' => $e->chantier->getKey(), 'numero' => $e->chantier->numero, 'titre' => $e->chantier->titre],
                'detenteur' => $e->detenteur === null ? null : ['id' => $e->detenteur->getKey(), 'name' => $e->detenteur->name],
                'reparateur' => $e->reparateur,
                'resultat' => $e->resultat,
                'resultat_libelle' => $e->resultat === null ? null : (OutilEvenement::RESULTATS[$e->resultat] ?? $e->resultat),
                'note' => $e->note,
                'auteur' => $e->auteur?->name,
                'cree_le' => $e->created_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    /**
     * L'essentiel d'un outil, pour une liste. Relations attendues : `chantier`, `detenteur`.
     *
     * @param Outil $outil
     * @param User|null $utilisateur
     * @return array<string, mixed>
     */
    public static function resume(Outil $outil, ?User $utilisateur): array
    {
        $chantier = $outil->chantier;
        $prix = (bool) $utilisateur?->can('bibliotheque.voir_prix_achat');

        return [
            'id' => $outil->getKey(),
            'numero' => $outil->numero,
            'designation' => $outil->designation,
            'marque' => $outil->marque,
            'modele' => $outil->modele,
            'numero_serie' => $outil->numero_serie,
            'categorie' => $outil->categorie,
            'date_achat' => $outil->date_achat?->toDateString(),
            'prix_achat_ht' => $prix && $outil->prix_achat_ht !== null ? number_format((float) $outil->prix_achat_ht, 2, '.', '') : null,
            'etat' => $outil->etat,
            'etat_libelle' => Outil::ETATS[(string) $outil->etat] ?? $outil->etat,
            'place' => $outil->place,
            'place_libelle' => Outil::PLACES[(string) $outil->place] ?? $outil->place,
            'a_l_inventaire' => $outil->aLInventaire(),
            'chantier' => $chantier === null ? null : ['id' => $chantier->getKey(), 'numero' => $chantier->numero, 'titre' => $chantier->titre],
            'detenteur' => $outil->detenteur === null ? null : ['id' => $outil->detenteur->getKey(), 'name' => $outil->detenteur->name],
            'reparateur' => $outil->reparateur,
            'controle_periodicite_mois' => $outil->controle_periodicite_mois,
            'prochain_controle_le' => $outil->prochain_controle_le?->toDateString(),
            'controle_depasse' => self::controleDepasse($outil),
        ];
    }

    /**
     * Les outils qui se trouvent sur un chantier, pour la fiche du chantier
     * (sans les outils perdus : ils ne sont plus à l'inventaire).
     *
     * @param Chantier $chantier
     * @return list<array<string, mixed>>
     */
    public static function duChantier(Chantier $chantier): array
    {
        return Outil::query()
            ->where('place', Outil::CHANTIER)
            ->where('chantier_id', $chantier->getKey())
            ->whereNotIn('etat', Outil::HORS_INVENTAIRE)
            ->orderBy('numero')
            ->get()
            ->map(fn (Outil $outil): array => [
                'id' => $outil->getKey(),
                'numero' => $outil->numero,
                'designation' => $outil->designation,
                'etat' => $outil->etat,
                'etat_libelle' => Outil::ETATS[(string) $outil->etat] ?? $outil->etat,
                'controle_depasse' => self::controleDepasse($outil),
            ])->all();
    }

    /**
     * @param Outil $outil
     * @return bool Le contrôle est-il en retard ? Seulement pour un outil à l'inventaire.
     */
    public static function controleDepasse(Outil $outil): bool
    {
        return $outil->aLInventaire()
            && $outil->prochain_controle_le !== null
            && $outil->prochain_controle_le->toDateString() < AutomatisationsDevis::aujourdhui()->toDateString();
    }
}
