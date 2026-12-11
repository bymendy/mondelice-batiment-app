<?php

namespace App\States\Chantier;

/**
 * Les travaux ont commencé.
 *
 * Passages autorisés : voir ChantierState::config().
 */
class EnCours extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'en_cours';
}
