<?php

namespace App\States\Chantier;

/**
 * L'équipe et les fournitures sont prêtes.
 *
 * Passages autorisés : voir ChantierState::config().
 */
class PretADemarrer extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'pret_a_demarrer';
}
