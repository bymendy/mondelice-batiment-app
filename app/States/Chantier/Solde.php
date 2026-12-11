<?php

namespace App\States\Chantier;

/**
 * Tout est payé.
 *
 * Passages autorisés : voir ChantierState::config().
 */
class Solde extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'solde';
}
