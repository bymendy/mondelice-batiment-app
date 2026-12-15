<?php

namespace App\Services\Achats;

/**
 * Statuts d'une commande fournisseur (tâche 3.10, décision du 14 décembre
 * 2026). Le cadrage n'en donnait pas : ces cinq statuts ont été validés avec
 * l'utilisateur. Au lot A1, une commande reste « Brouillon » ; les passages
 * et la réception viennent au lot A2.
 */
final class StatutsCommande
{
    public const INITIAL = 'brouillon';

    /**
     * @var array<string, string> Nom technique => libellé.
     */
    public const LIBELLES = [
        'brouillon' => 'Brouillon',
        'commandee' => 'Commandée',
        'recue_partiellement' => 'Reçue en partie',
        'recue' => 'Reçue',
        'annulee' => 'Annulée',
    ];

    /**
     * @param string $statut
     * @return string Le libellé, ou le nom technique s'il est inconnu.
     */
    public static function libelle(string $statut): string
    {
        return self::LIBELLES[$statut] ?? $statut;
    }
}
