<?php

/**
 * Moteur de PDF (lot P2, décisions du 4 et du 6 décembre 2026).
 *
 * Gotenberg est un conteneur à part : l'application lui envoie une page HTML,
 * il renvoie le PDF. Rien n'est propre à un hébergeur.
 */
return [
    'gotenberg' => [
        // Adresse du conteneur, vue depuis l'application.
        'url' => env('GOTENBERG_URL', 'http://gotenberg:3000'),
        // Durée maximale d'attente, en secondes.
        'delai' => (int) env('GOTENBERG_DELAI', 30),
    ],
];
