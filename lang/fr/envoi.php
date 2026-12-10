<?php

/**
 * Textes de l'envoi suivi (lot 3.7-B1) : e-mail au client et page du client.
 * Ce sont des textes fixes ; les modèles d'e-mails modifiables viendront au
 * lot 3.7-B2. Les mots entre deux-points (:numero) sont remplacés.
 */
return [
    'devis' => [
        'titre' => 'Devis',
        'sujet' => 'Votre devis n° :numero — :entreprise',
        'intro' => ':entreprise vous adresse le devis n° :numero.',
        'bouton_email' => 'Consulter le devis',
        'bouton_page' => 'Télécharger le devis',
    ],
    'avenant' => [
        'titre' => 'Avenant',
        'sujet' => 'Votre avenant n° :numero — :entreprise',
        'intro' => ':entreprise vous adresse l\'avenant n° :numero.',
        'bouton_email' => 'Consulter l\'avenant',
        'bouton_page' => 'Télécharger l\'avenant',
    ],
    'bonjour' => 'Bonjour,',
    'objet' => 'Objet : :objet',
    'montant' => 'Montant : :montant TTC',
    'validite_lien' => 'Ce lien est valable jusqu\'au :date.',
    'lien_texte' => 'Si le bouton ne fonctionne pas, copiez cette adresse dans votre navigateur :',
    'transparence' => 'La consultation de ce document est signalée à :entreprise.',
    'repondre' => 'Pour toute question, répondez simplement à ce message.',
    'cordialement' => 'Cordialement,',
    'page' => [
        'numero' => 'Numéro',
        'date' => 'Date',
        'valable' => 'Valable jusqu\'au',
        'client' => 'Client',
        'objet' => 'Objet',
        'total' => 'Total TTC',
        'aide' => 'Le document s\'ouvre au format PDF.',
        'contact' => 'Une question ? Contactez :entreprise',
    ],
    'indisponible' => [
        'titre' => 'Document indisponible',
        'inconnu' => 'Ce lien n\'est pas reconnu. Vérifiez l\'adresse reçue dans votre e-mail.',
        'expire' => 'Ce lien n\'est plus valable : la durée de validité du document est dépassée.',
        'annule' => 'Ce lien a été remplacé par un lien plus récent. Utilisez le dernier e-mail reçu.',
        'indisponible' => 'Ce document n\'est plus disponible.',
        'illisible' => 'Le document ne peut pas être affiché pour le moment.',
        'contact' => 'Pour le recevoir de nouveau, contactez :entreprise.',
    ],
];
