<?php

namespace App\Services\Entreprise;

use App\Enums\TypeClient;
use App\Models\CgvVersion;
use App\Models\Client;
use App\Models\ConditionsReglement;
use App\Models\Devis;
use App\Models\Entreprise;
use App\Support\FormatDocument;

/**
 * Conditions générales de l'entreprise courante (lot P3b, règles du 9 décembre 2026).
 *
 *  - Les CGV sont une liste de clauses ; chaque clause vise un public : tous,
 *    particulier ou professionnel.
 *  - Aucun chiffre n'est écrit dans le texte : on écrit une variable, par
 *    exemple `{{acompte_pct}}`, et sa valeur est mise à l'impression. Les CGV
 *    disent ainsi toujours la même chose que le devis et les réglages.
 *  - Une variable sans valeur est imprimée « [à compléter] » : un oubli se voit.
 */
final class Cgv
{
    /** Délai légal de rétractation, en jours : il n'est pas réglable. */
    public const DELAI_RETRACTATION_JOURS = 14;

    /**
     * Variables acceptées dans le texte : nom => ce qu'elle écrit et d'où vient sa valeur.
     *
     * @var array<string, string>
     */
    public const VARIABLES = [
        'entreprise.raison_sociale' => 'Raison sociale (profil de l\'entreprise)',
        'entreprise.ville_siege' => 'Ville du siège (profil de l\'entreprise)',
        'indice_revision' => 'Indice de révision des prix (conditions de règlement)',
        'acompte_pct' => 'Acompte à la commande (devis ; à défaut, conditions de règlement)',
        'delai_paiement_acompte' => 'Délai de paiement de l\'acompte (conditions de règlement)',
        'delai_paiement_situations' => 'Délai de paiement des factures (conditions de règlement)',
        'taux_penalites_retard' => 'Taux des pénalités de retard (conditions de règlement)',
        'majoration_impaye_pct' => 'Majoration d\'une facture impayée (conditions de règlement)',
        'indemnite_recouvrement' => 'Indemnité forfaitaire de recouvrement (conditions de règlement)',
        'validite_offre' => 'Durée de validité de l\'offre (devis)',
        'tribunal_competent' => 'Tribunal compétent (conditions de règlement)',
        'delai_retractation_jours' => 'Délai de rétractation (valeur légale, fixe)',
        'indemnite_annulation_pct' => 'Indemnité d\'annulation (conditions de règlement)',
        'mediateur_consommation' => 'Médiateur de la consommation (profil de l\'entreprise)',
        'tarif_regie' => 'Tarif des travaux en régie (conditions de règlement)',
    ];

    /** Variables dont la valeur vient du devis : sans devis, elles ne sont pas « manquantes ». */
    public const DU_DEVIS = ['validite_offre'];

    private const MOTIF = '/\{\{\s*([A-Za-z0-9_.]+)\s*\}\}/';

    /**
     * @return CgvVersion|null La version en vigueur : la dernière créée.
     */
    public static function courante(): ?CgvVersion
    {
        return CgvVersion::query()->orderByDesc('version')->first();
    }

    /**
     * @param string $langue
     * @return list<array{titre: string|null, texte: string, public: string}> Le modèle de départ.
     */
    public static function modele(string $langue = 'fr'): array
    {
        $fichier = lang_path($langue . '/cgv_modele.php');

        return is_file($fichier) ? (array) require $fichier : (array) require lang_path('fr/cgv_modele.php');
    }

    /**
     * @param array<int, array<string, mixed>> $clauses
     * @return list<string> Noms des variables écrites dans les clauses, sans doublon.
     */
    public static function variablesDe(array $clauses): array
    {
        $texte = implode("\n", array_map(fn (array $clause): string => ($clause['titre'] ?? '') . "\n" . ($clause['texte'] ?? ''), $clauses));
        preg_match_all(self::MOTIF, $texte, $trouvees);

        return array_values(array_unique($trouvees[1]));
    }

    /**
     * Valeur de chaque variable, déjà mise en forme ; null si elle n'est pas renseignée.
     *
     * @param Entreprise $entreprise
     * @param ConditionsReglement $conditions
     * @param Devis|null $devis Sans devis : les valeurs de l'entreprise seules.
     * @param string $langue
     * @return array<string, string|null>
     */
    public static function valeurs(Entreprise $entreprise, ConditionsReglement $conditions, ?Devis $devis = null, string $langue = 'fr'): array
    {
        $format = FormatDocument::pour($entreprise);
        $t = fn (string $cle, array $valeurs = []): string => (string) trans('documents.cgv.' . $cle, $valeurs, $langue);
        $texte = fn ($valeur): ?string => trim((string) $valeur) === '' ? null : trim((string) $valeur);
        $pourcentage = fn ($valeur): ?string => $valeur === null ? null : $format->pourcentage($valeur);

        $acompte = $devis?->acompte_pct ?? $conditions->acompte_pct;
        $delai = null;
        if ($conditions->delai_jours !== null) {
            $delai = $conditions->delai_jours === 0
                ? $t('delai_reception')
                : $t($conditions->type_delai === 'fin_de_mois' ? 'delai_fin_de_mois' : 'delai_net', ['jours' => (string) $conditions->delai_jours]);
        }
        $mediateur = implode(', ', array_filter(array_map(
            fn ($valeur): string => trim((string) $valeur),
            [$entreprise->mediateur_nom, $entreprise->mediateur_adresse, $entreprise->mediateur_site]
        )));

        return [
            'entreprise.raison_sociale' => $texte($entreprise->raison_sociale),
            'entreprise.ville_siege' => $texte($entreprise->ville),
            'indice_revision' => $texte($conditions->indice_revision),
            'acompte_pct' => $pourcentage($acompte),
            'delai_paiement_acompte' => $texte($conditions->delai_paiement_acompte),
            'delai_paiement_situations' => $delai,
            'taux_penalites_retard' => $pourcentage($conditions->taux_penalites),
            'majoration_impaye_pct' => $pourcentage($conditions->majoration_impaye_pct),
            'indemnite_recouvrement' => $conditions->indemnite_recouvrement === null ? null : $format->montant($conditions->indemnite_recouvrement),
            'validite_offre' => $devis === null || $devis->validite_jours === null ? null : $t('jours', ['jours' => (string) $devis->validite_jours]),
            'tribunal_competent' => $texte($conditions->tribunal_competent),
            'delai_retractation_jours' => $t('jours', ['jours' => (string) self::DELAI_RETRACTATION_JOURS]),
            'indemnite_annulation_pct' => $pourcentage($conditions->indemnite_annulation_pct),
            'mediateur_consommation' => $mediateur === '' ? null : $mediateur,
            'tarif_regie' => $texte($conditions->tarif_regie),
        ];
    }

    /**
     * Les clauses à imprimer pour un client, variables remplacées.
     *
     * Un particulier lit les clauses « tous » et « particulier » ; tout autre
     * client, les clauses « tous » et « professionnel ». Si la clause qui
     * porte le titre d'un article n'est pas imprimée, le titre passe à la
     * clause suivante du même article.
     *
     * @param array<int, array<string, mixed>> $clauses
     * @param Client|null $client
     * @param array<string, string|null> $valeurs
     * @param string $aCompleter Texte écrit à la place d'une variable sans valeur.
     * @return list<array{titre: string|null, texte: string}>
     */
    public static function pourClient(array $clauses, ?Client $client, array $valeurs, string $aCompleter): array
    {
        $public = $client !== null && $client->type === TypeClient::Particulier ? 'particulier' : 'professionnel';
        $remplacer = fn (?string $texte): string => (string) preg_replace_callback(
            self::MOTIF,
            fn (array $trouve): string => $valeurs[$trouve[1]] ?? $aCompleter,
            (string) $texte
        );

        $imprimees = [];
        $titreEnAttente = null;
        foreach ($clauses as $clause) {
            $titre = trim((string) ($clause['titre'] ?? ''));
            if ($titre !== '') {
                // Un nouveau titre ouvre un nouvel article : le titre en attente du précédent est abandonné.
                $titreEnAttente = null;
            }
            if (! in_array($clause['public'] ?? 'tous', ['tous', $public], true)) {
                $titreEnAttente = $titre !== '' ? $titre : $titreEnAttente;

                continue;
            }
            $titre = $titre !== '' ? $titre : (string) $titreEnAttente;
            $titreEnAttente = null;
            $imprimees[] = ['titre' => $titre === '' ? null : $remplacer($titre), 'texte' => $remplacer($clause['texte'] ?? '')];
        }

        return $imprimees;
    }
}
