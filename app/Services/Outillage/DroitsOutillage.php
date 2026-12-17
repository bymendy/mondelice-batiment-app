<?php

namespace App\Services\Outillage;

use App\Models\Parametre;
use App\Models\User;

/**
 * Qui voit et qui gère l'outillage (tâche 3.10, lot A5, décision du
 * 16 décembre 2026).
 *
 * Ces droits ne sont pas dans la matrice des permissions : la Direction les
 * choisit, rôle par rôle, dans les réglages de son entreprise (huit réglages
 * `outillage_voir_*` et `outillage_gerer_*`).
 *
 *  - La Direction voit et gère toujours.
 *  - Rôles que la Direction peut cocher : Commercial, Conducteur de travaux,
 *    Administratif, Ressources Humaines.
 *  - Gérer suppose voir.
 *  - Le Salarié terrain n'a pas accès à l'outillage. Avec le module
 *    Planning, il verra la liste des outils de ses chantiers.
 */
final class DroitsOutillage
{
    /** Rôle => suffixe de la clé du réglage. */
    public const ROLES = [
        'Commercial' => 'commercial',
        'Conducteur travaux' => 'conducteur',
        'Administratif' => 'administratif',
        'Ressources Humaines' => 'rh',
    ];

    /**
     * @param User|null $utilisateur
     * @return bool
     */
    public static function voit(?User $utilisateur): bool
    {
        return self::a($utilisateur, 'voir') || self::a($utilisateur, 'gerer');
    }

    /**
     * @param User|null $utilisateur
     * @return bool
     */
    public static function gere(?User $utilisateur): bool
    {
        return self::a($utilisateur, 'gerer');
    }

    /**
     * @param User|null $utilisateur
     * @param string $droit voir | gerer
     * @return bool
     */
    private static function a(?User $utilisateur, string $droit): bool
    {
        if ($utilisateur === null) {
            return false;
        }
        if ($utilisateur->hasRole('Direction')) {
            return true;
        }
        foreach (self::ROLES as $role => $suffixe) {
            if ($utilisateur->hasRole($role) && Parametre::lire("outillage_{$droit}_{$suffixe}")) {
                return true;
            }
        }

        return false;
    }
}
