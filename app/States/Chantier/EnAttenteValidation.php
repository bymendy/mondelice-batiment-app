<?php

namespace App\States\Chantier;

/**
 * Les travaux sont finis ; ils attendent un contrôle.
 *
 * Passages autorisés : voir ChantierState::config().
 */
class EnAttenteValidation extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'en_attente_validation';
}
