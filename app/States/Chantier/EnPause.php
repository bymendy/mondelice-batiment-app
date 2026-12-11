<?php

namespace App\States\Chantier;

/**
 * Interruption prévue ou courte (congés, intempéries).
 *
 * Passages autorisés : voir ChantierState::config().
 */
class EnPause extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'en_pause';
}
