<?php

namespace App\States\Chantier;

/**
 * Le client a confirmé les dates.
 *
 * Passages autorisés : voir ChantierState::config().
 */
class Confirme extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'confirme';
}
