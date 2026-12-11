<?php

namespace App\States\Chantier;

/**
 * Le chantier ne se fera pas, ou s'est arrêté.
 *
 * Passages autorisés : voir ChantierState::config().
 */
class Annule extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'annule';
}
