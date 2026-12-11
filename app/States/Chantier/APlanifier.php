<?php

namespace App\States\Chantier;

/**
 * Le chantier est retenu ; il attend des dates.
 *
 * Passages autorisés : voir ChantierState::config().
 */
class APlanifier extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'a_planifier';
}
