<?php

namespace App\Services\Chantiers;

/**
 * Les 15 statuts du chantier et leurs libellés (règles du 11 décembre 2026) :
 * les 14 du cadrage, plus « Annulé ».
 *
 * Au lot C1, un chantier naît « Créé » et y reste : les passages d'un statut
 * à l'autre, les motifs et les interruptions (« En pause », « Bloqué »)
 * viennent au lot C2.
 */
final class StatutsChantier
{
    public const INITIAL = 'cree';

    /** @var array<string, string> */
    public const LIBELLES = [
        'cree' => 'Créé',
        'a_planifier' => 'À planifier',
        'planifie' => 'Planifié',
        'confirme' => 'Confirmé',
        'pret_a_demarrer' => 'Prêt à démarrer',
        'en_cours' => 'En cours',
        'en_pause' => 'En pause',
        'bloque' => 'Bloqué',
        'en_attente_validation' => 'En attente de validation',
        'termine' => 'Terminé',
        'receptionne' => 'Réceptionné',
        'solde' => 'Soldé',
        'sav' => 'SAV',
        'clos' => 'Clos',
        'annule' => 'Annulé',
    ];

    /**
     * @param string $statut
     * @return string Le libellé ; un statut inconnu est rendu tel quel.
     */
    public static function libelle(string $statut): string
    {
        return self::LIBELLES[$statut] ?? $statut;
    }
}
