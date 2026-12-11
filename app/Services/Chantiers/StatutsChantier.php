<?php

namespace App\Services\Chantiers;

/**
 * Les 15 statuts du chantier, leurs libellés et leurs familles (règles du
 * 11 décembre 2026) : les 14 du cadrage, plus « Annulé ».
 *
 * Les passages permis sont déclarés dans App\States\Chantier\ChantierState ;
 * les conditions, les motifs et les confirmations sont dans
 * ChangementStatutChantier.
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

    /** Les statuts de préparation, dans l'ordre. @var list<string> */
    public const PREPARATION = ['cree', 'a_planifier', 'planifie', 'confirme', 'pret_a_demarrer'];

    /** @var list<string> */
    public const TRAVAUX = ['en_cours', 'en_pause', 'bloque', 'en_attente_validation'];

    /** @var list<string> */
    public const FIN = ['termine', 'receptionne', 'solde', 'sav', 'clos'];

    /**
     * @param string $statut
     * @return string Le libellé ; un statut inconnu est rendu tel quel.
     */
    public static function libelle(string $statut): string
    {
        return self::LIBELLES[$statut] ?? $statut;
    }

    /**
     * @param string $statut
     * @return string preparation, travaux, fin ou arret.
     */
    public static function famille(string $statut): string
    {
        return match (true) {
            in_array($statut, self::PREPARATION, true) => 'preparation',
            in_array($statut, self::TRAVAUX, true) => 'travaux',
            in_array($statut, self::FIN, true) => 'fin',
            default => 'arret',
        };
    }
}
