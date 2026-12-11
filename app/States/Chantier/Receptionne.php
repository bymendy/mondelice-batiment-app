<?php

namespace App\States\Chantier;

/**
 * Le client a signé la réception : les garanties commencent.
 *
 * Passages autorisés : voir ChantierState::config().
 */
class Receptionne extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'receptionne';
}
