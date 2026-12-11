<?php

namespace App\States\Chantier;

/**
 * La fiche existe ; elle peut être incomplète.
 *
 * Passages autorisés : voir ChantierState::config().
 */
class Cree extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'cree';
}
