<?php

namespace App\States\Chantier;

/**
 * Le dossier est fermé.
 *
 * Passages autorisés : voir ChantierState::config().
 */
class Clos extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'clos';
}
