<?php

namespace App\States\Chantier;

/**
 * Interruption subie (impayé, fourniture manquante, litige).
 *
 * Passages autorisés : voir ChantierState::config().
 */
class Bloque extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'bloque';
}
