<?php

/**
 * Textes imprimés sur les documents (lot P2). Aucun texte n'est écrit en dur
 * dans le code : une autre langue se fera en ajoutant un fichier comme
 * celui-ci (décision du 4 décembre 2026).
 *
 * Les mentions légales ci-dessous sont à faire valider par un juriste.
 */
return [
    'devis' => 'Devis',
    'avenant' => 'Avenant n° :rang',
    'avenant_sans_rang' => 'Avenant',
    'au_devis' => 'au devis n° :numero',
    'version' => 'Version :rang',
    'brouillon' => 'Brouillon',
    'numero' => 'Numéro',
    'non_numerote' => 'non numéroté',
    'date' => 'Date',
    'validite' => 'Valable jusqu\'au',
    'objet' => 'Objet',
    'engagements' => 'Nos engagements',
    'label_numero' => 'n° :numero',
    'client' => 'Client',
    'chantier' => 'Adresse du chantier',
    'chantier_identique' => 'Identique à l\'adresse du client',
    'telephone' => 'Tél.',
    'identifiant' => 'Identifiant',
    'identifiant_FR' => 'SIRET',
    'tva_intracom' => 'TVA',
    'code_ape' => 'APE',
    'capital' => 'au capital de :montant',

    'colonnes' => [
        'designation' => 'Désignation',
        'quantite' => 'Qté',
        'unite' => 'Unité',
        'prix_unitaire' => 'P.U. HT',
        'remise' => 'Remise',
        'tva' => 'TVA',
        'total' => 'Total HT',
    ],
    'reference_dtu' => 'Référence : :dtu',
    'emplacement' => 'Emplacement : :libelle',
    'sous_total' => 'Sous-total :lot',
    'aucune_ligne' => 'Ce devis ne contient encore aucune ligne.',

    'totaux' => [
        'brut' => 'Total HT avant remise',
        'remises_lignes' => 'Remises sur les lignes',
        'remises_lots' => 'Remises sur les lots',
        'ht' => 'Total HT',
        'tva' => 'TVA :taux sur :base',
        'ttc' => 'Total TTC',
        'acompte' => 'Acompte à la commande (:pct)',
    ],

    'mentions' => [
        'titre_tva' => 'TVA',
        'tva_franchise' => 'TVA non applicable, article 293 B du Code général des impôts.',
        'tva_autoliquidation' => 'Autoliquidation : la TVA est due par le preneur (article 283, 2 nonies du Code général des impôts).',
        'tva_association' => 'TVA non applicable.',
        'tva_reduite' => 'Taux réduit de TVA : en signant ce devis, le client certifie que les travaux portent sur un logement achevé depuis plus de deux ans et qu\'ils remplissent les conditions prévues par le Code général des impôts.',
        'titre_assurance' => 'Assurance',
        'decennale' => 'Assurance décennale : :assureur, contrat n° :numero.',
        'decennale_zone' => 'Zone couverte : :zone.',
        'titre_reglement' => 'Conditions de règlement',
        'modes' => 'Modes de règlement acceptés : :modes.',
        'mode_virement' => 'virement',
        'mode_cheque' => 'chèque',
        'mode_carte' => 'carte bancaire',
        'mode_especes' => 'espèces',
        'ordre_cheque' => 'Chèques à l\'ordre de :ordre.',
        'acompte' => 'Acompte de :pct à la commande.',
        // Texte à faire relire par un juriste, comme les conditions générales.
        'retenue_garantie' => 'Retenue de garantie de :pct du montant :base des travaux, appliquée sur chaque situation. Elle est libérée un an après la réception des travaux, sauf opposition motivée du client (loi n° 71-584 du 16 juillet 1971). Elle peut être remplacée par une caution bancaire.',
        'virement' => 'Virement sur le compte : IBAN :iban.',
        'virement_bic' => 'Virement sur le compte : IBAN :iban, BIC :bic.',
        'titre_dechets' => 'Gestion des déchets',
        'dechets_quantite' => 'Quantité de déchets estimée pour ce chantier : :quantite :unite.',
        'dechets_unite_m3' => 'm³',
        'dechets_unite_tonne' => 't',
        'dechets_unite_kg' => 'kg',
        'dechets_cout' => 'Coût estimé de l\'enlèvement et de la gestion des déchets : :montant HT.',
        'titre_mediateur' => 'Médiation de la consommation',
        'mediateur' => 'En cas de litige, le client peut saisir gratuitement le médiateur de la consommation : :coordonnees.',
        'titre_libres' => 'Informations complémentaires',
        'delai_net' => 'Solde payable à :jours jours.',
        'delai_fin_de_mois' => 'Solde payable à :jours jours fin de mois.',
        'delai_reception' => 'Solde payable à réception de la facture.',
        'penalites' => 'En cas de retard de paiement, des pénalités sont dues au taux annuel de :taux.',
        'indemnite' => 'Pour un client professionnel, une indemnité forfaitaire de :montant est due pour frais de recouvrement.',
    ],

    'cgv' => [
        'titre' => 'Conditions générales',
        'version' => 'Version :version',
        'accord' => 'Le client reconnaît avoir reçu les conditions générales jointes à ce devis (version :version).',
        'a_completer' => '[à compléter]',
        'jours' => ':jours jours',
        'delai_net' => ':jours jours',
        'delai_fin_de_mois' => ':jours jours fin de mois',
        'delai_reception' => 'réception de la facture',
    ],

    'accord' => [
        'titre' => 'Bon pour accord',
        'consigne' => 'Date et signature du client, précédées de la mention manuscrite « Bon pour accord ».',
        'date' => 'Date :',
        'nom' => 'Nom du signataire :',
        'signature' => 'Signature :',
    ],

    'page' => 'Page',
    'fichier_devis' => 'Devis',
    'fichier_avenant' => 'Avenant',
];
