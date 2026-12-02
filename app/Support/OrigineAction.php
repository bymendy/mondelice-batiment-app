<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Origine d'une action écrite au journal : humaine (par défaut) ou système.
 *
 * Une automatisation enveloppe son travail dans `OrigineAction::systeme()`.
 * Tant que le travail dure, chaque entrée ajoutée au journal d'actions porte
 * `triggered_by = system` et le nom de la règle (`automation_rule`) : voir
 * App\Models\Activity. Dès que le travail est fini, même sur une erreur, les
 * entrées redeviennent « humaines ».
 *
 * Décision à l'origine : cadre Éthique by Design, explicabilité des
 * automatisations (une action du système se retrouve dans le journal avec la
 * règle qui l'a produite).
 */
final class OrigineAction
{
    /**
     * Règle d'automatisation en cours, ou null pour une action humaine.
     *
     * @var string|null
     */
    private static ?string $regle = null;

    /**
     * Exécute une action au nom du système.
     *
     * @param string $regle Nom court de la règle (20 caractères au plus, taille de la colonne).
     * @param callable $action
     * @return mixed Ce que renvoie l'action.
     *
     * @throws InvalidArgumentException Si le nom de la règle est vide ou trop long.
     */
    public static function systeme(string $regle, callable $action): mixed
    {
        if ($regle === '' || mb_strlen($regle) > 20) {
            throw new InvalidArgumentException("Nom de règle d'automatisation invalide : {$regle}");
        }

        $precedente = self::$regle;
        self::$regle = $regle;

        try {
            return $action();
        } finally {
            self::$regle = $precedente;
        }
    }

    /**
     * @return string|null Règle en cours, ou null si l'action est humaine.
     */
    public static function regle(): ?string
    {
        return self::$regle;
    }
}
