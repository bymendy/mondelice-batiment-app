<?php

namespace App\States\Chantier;

/**
 * Une demande de service après-vente est ouverte.
 *
 * Passages autorisés : voir ChantierState::config().
 */
class Sav extends ChantierState
{
    /**
     * Nom enregistré dans la colonne `statut` de la table `chantiers`.
     *
     * @var string|null
     */
    public static ?string $name = 'sav';
}
