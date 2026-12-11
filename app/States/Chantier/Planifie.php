<?php

namespace App\States\Chantier;

/**
 * Les dates prévues et le responsable sont fixés.
 *
 * Passages autorisés : voir ChantierState::config().
 */
class Planifie extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'planifie';
}
