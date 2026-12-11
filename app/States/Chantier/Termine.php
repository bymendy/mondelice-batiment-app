<?php

namespace App\States\Chantier;

/**
 * Les travaux sont finis et contrôlés.
 *
 * Passages autorisés : voir ChantierState::config().
 */
class Termine extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'termine';
}
