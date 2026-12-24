<?php

namespace App\Services\Chantiers;

use App\Models\Chantier;
use App\Models\ChantierStatut;
use App\Models\Devis;
use App\Models\User;
use App\Services\Devis\MarcheDevis;

/**
 * Ce que l'API dit d'un chantier : ses liens, son statut, les passages
 * possibles, l'historique des statuts et le montant du marché.
 *
 * Le chantier est visible de tous ceux qui ont chantiers.voir ; le montant
 * du marché suit le droit de voir les devis (décision du 11 décembre 2026).
 */
final class FicheChantier
{
    /**
     * @param Chantier $chantier
     * @param User $utilisateur
     * @return array<string, mixed>
     */
    public static function pour(Chantier $chantier, User $utilisateur): array
    {
        $chantier->load(['client', 'adresseChantier', 'opportunite:id,titre', 'responsable:id,name', 'createur:id,name']);
        $devis = $chantier->devis_id === null ? null : Devis::withTrashed()->find($chantier->devis_id);
        // Le chantier est visible de tous ; les montants suivent le droit de voir les devis.
        $montants = $devis !== null && $utilisateur->can('devis.voir');
        $marche = $montants ? MarcheDevis::pour($devis, null) : [];
        $statut = (string) $chantier->statut;

        return array_merge($chantier->toArray(), [
            'statut_libelle' => StatutsChantier::libelle($statut),
            'statut_famille' => StatutsChantier::famille($statut),
            // Tâche 3.9 : ce qui reste à compléter sur un chantier né d'un devis.
            'a_completer' => $chantier->adresse_chantier_id === null ? ['adresse_chantier_id'] : [],
            // Tâche 3.10, lot A2 : ce qui est commandé et reçu pour le chantier, pour ceux qui voient les commandes.
            'achats' => $utilisateur->can('commandes_fournisseur.voir') ? \App\Services\Achats\AchatsChantier::pour($chantier) : null,
            // Tâche 3.10, lot A5 : les outils qui se trouvent sur le chantier, pour ceux qui voient l'outillage.
            'outils' => \App\Services\Outillage\DroitsOutillage::voit($utilisateur) ? \App\Services\Outillage\FicheOutil::duChantier($chantier) : null,
            // Tâche 3.11, lot PL1 : les interventions à venir du chantier, pour ceux qui voient le planning.
            'interventions' => $utilisateur->can('planning.voir') ? \App\Services\Planning\FichePlanning::duChantier($chantier) : null,
            // Tâche 3.12 : les heures pointées sur le chantier (pointages actifs), pour ceux qui les voient.
            'pointages' => \App\Services\Pointages\FichePointage::duChantier($chantier, $utilisateur),
            // Tâche 3.13 : les situations de travaux validées et l'avancement du marché, pour ceux qui les voient.
            'situations' => \App\Services\Situations\FicheSituation::duChantier($chantier, $utilisateur),
            // Tâche 3.14 : les factures émises, l'acompte et les situations à facturer, pour ceux qui voient les factures.
            'factures' => \App\Services\Factures\FicheFacture::duChantier($chantier, $utilisateur),
            // Tâche 3.15, lot B : les garanties légales, calculées depuis la date de réception. Rien sans réception.
            'garanties' => GarantiesChantier::pour($chantier),
            // Lot C2 : ce que l'utilisateur peut faire ensuite, s'il a le droit de modifier.
            'passages_possibles' => $utilisateur->can('chantiers.modifier') ? ChangementStatutChantier::possibles($chantier) : [],
            'historique_statuts' => ChantierStatut::query()
                ->where('chantier_id', $chantier->getKey())
                ->with('auteur:id,name')
                ->orderBy('id')
                ->get()
                ->map(fn (ChantierStatut $ligne): array => [
                    'de' => $ligne->statut_depuis,
                    'vers' => $ligne->statut_vers,
                    'vers_libelle' => StatutsChantier::libelle($ligne->statut_vers),
                    'motif' => $ligne->motif,
                    'auteur' => $ligne->auteur?->name,
                    'change_le' => $ligne->change_le?->toIso8601String(),
                ])->all(),
            'devis' => $devis === null ? null : [
                'id' => $devis->getKey(),
                'numero' => $devis->numero,
                'titre' => $devis->titre,
                'statut' => (string) $devis->statut,
            ],
            'marche' => $marche['marche'] ?? null,
            'avenants' => $marche['avenants'] ?? [],
        ]);
    }
}
