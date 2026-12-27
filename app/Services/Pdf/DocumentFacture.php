<?php

namespace App\Services\Pdf;

use App\Enums\TypeClient;
use App\Models\Assurance;
use App\Models\ConditionsReglement;
use App\Models\Devis;
use App\Models\Entreprise;
use App\Models\Facture;
use App\Models\LigneDevis;
use App\Models\LotDevis;
use App\Models\Paiement;
use App\Models\Parametre;
use App\Models\SituationLigne;
use App\Services\Entreprise\LabelsEntreprise;
use App\Services\Entreprise\LogoEntreprise;
use App\Services\Devis\AutomatisationsDevis;
use App\Services\Entreprise\ProfilEntreprise;
use App\Services\Factures\GestionReglements;
use App\Services\Situations\GestionSituations;
use App\Support\FormatDocument;
use App\Support\TexteEnrichi;
use Illuminate\Support\Collection;

/**
 * La facture telle qu'elle est imprimée pour le client (tâche 3.14, lot D1,
 * règles du 27 décembre 2026).
 *
 * Quatre documents : la facture d'acompte, la facture de situation, la
 * facture de solde (la situation qui atteint 100 %) et l'avoir. Un brouillon
 * s'imprime avec la marque « Brouillon », sans numéro.
 *
 * Cette classe prépare tout ce que la page affiche : les textes viennent du
 * fichier de traduction `documents`, les montants et les dates passent par
 * FormatDocument. La page ne calcule rien, et cette classe non plus : tous
 * les montants sont ceux que la facture et sa situation ont enregistrés.
 *
 * Une facture émise imprime le client et l'adresse du chantier figés à la
 * validation. Un brouillon imprime ceux du jour.
 *
 * Jamais imprimés : prix de revient, marges, sous-détail, notes internes.
 *
 * Les lignes d'une facture de situation : le descriptif complet de chaque
 * ligne par défaut ; le réglage `factures_descriptifs` permet de n'imprimer
 * que les titres. Dans les deux cas, chaque ligne donne son avancement et
 * le montant de la période.
 *
 * Un profil d'entreprise incomplet n'empêche pas de produire le PDF : les
 * mentions qui manquent ne sont simplement pas écrites.
 */
final class DocumentFacture
{
    private FormatDocument $format;

    private string $langue;

    /**
     * @param Entreprise $entreprise
     * @param ConditionsReglement $conditions
     * @param Collection<int, Assurance> $assurances
     * @param string|null $logo Logo prêt pour la page (« data:image/png;base64,... »).
     * @param list<array{nom: string, numero: string|null, visuel: string|null}> $labels Labels à imprimer.
     * @param bool $descriptifs Imprimer le descriptif complet de chaque ligne.
     */
    public function __construct(
        private Entreprise $entreprise,
        private ConditionsReglement $conditions,
        private Collection $assurances,
        private ?string $logo = null,
        private array $labels = [],
        private bool $descriptifs = true,
    ) {
        $this->format = FormatDocument::pour($entreprise);
        // Une langue sans fichier de traduction retombe sur le français.
        $langue = (string) ($entreprise->langue ?: 'fr');
        $this->langue = trans()->has('documents.facture', $langue, false) ? $langue : 'fr';
    }

    /**
     * Document de l'entreprise courante.
     *
     * @return self
     */
    public static function courant(): self
    {
        return new self(
            ProfilEntreprise::entreprise(),
            ProfilEntreprise::conditions(),
            ProfilEntreprise::assurances(),
            LogoEntreprise::pourDocument(),
            LabelsEntreprise::pourDocument(),
            (bool) Parametre::lire('factures_descriptifs'),
        );
    }

    /**
     * Les deux pages HTML envoyées au moteur de PDF.
     *
     * @param Facture $facture
     * @return array{corps: string, pied: string}
     */
    public function pages(Facture $facture): array
    {
        $donnees = $this->donnees($facture);

        return [
            'corps' => view('pdf.facture', $donnees)->render(),
            'pied' => view('pdf.pied', $donnees)->render(),
        ];
    }

    /**
     * Nom du fichier proposé au téléchargement.
     *
     * @param Facture $facture
     * @return string
     */
    public function nomDeFichier(Facture $facture): string
    {
        $type = $this->t((string) $facture->type === Facture::AVOIR ? 'facture.fichier_avoir' : 'facture.fichier_facture');
        $numero = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($facture->numero ?: $this->t('brouillon')));

        return $type . '-' . trim((string) $numero, '-') . '.pdf';
    }

    /**
     * Tout ce que la page affiche, déjà mis en forme.
     *
     * @param Facture $facture
     * @return array<string, mixed>
     */
    public function donnees(Facture $facture): array
    {
        $brouillon = (string) $facture->statut === Facture::BROUILLON;
        $client = $this->client($facture, $brouillon);
        $chantier = $facture->chantier;

        return [
            'langue' => $this->langue,
            't' => (array) trans('documents', [], $this->langue),
            'brouillon' => $brouillon,
            'logo' => $this->logo,
            'labels' => $this->labels,
            'entreprise' => $this->blocEntreprise(),
            'titre' => $this->titre($facture),
            'sous_titre' => $this->sousTitre($facture),
            'numero' => $facture->numero ?: $this->t('non_numerote'),
            'reperes' => $this->reperes($facture),
            'client' => ['nom' => (string) ($client['nom'] ?? ''), 'lignes' => $this->lignesClient($client)],
            'chantier' => $this->lignesAdresse($this->adresseChantier($facture, $brouillon)),
            'objet' => $chantier === null ? '' : trim($chantier->numero . ' — ' . $chantier->titre, ' —'),
            'situation' => (string) $facture->type === Facture::SITUATION,
            'groupes' => $this->groupes($facture),
            'totaux' => $this->totaux($facture),
            'detail_tva' => $this->detailTva($facture),
            'mentions' => $this->mentions($facture, $client),
            'pied' => $this->pied(),
        ];
    }

    /**
     * @param string $cle Clé du fichier de traduction `documents`.
     * @param array<string, string> $valeurs
     * @return string
     */
    private function t(string $cle, array $valeurs = []): string
    {
        return (string) trans('documents.' . $cle, $valeurs, $this->langue);
    }

    /**
     * La dernière situation, à 100 %, est la facture de solde.
     *
     * @param Facture $facture
     * @return bool
     */
    private function solde(Facture $facture): bool
    {
        return (string) $facture->type === Facture::SITUATION
            && $facture->situation !== null
            && (float) $facture->situation->avancement_pct >= 100.0;
    }

    /**
     * @param Facture $facture
     * @return string « Facture d'acompte », « Facture », « Facture de solde » ou « Avoir ».
     */
    private function titre(Facture $facture): string
    {
        return match (true) {
            (string) $facture->type === Facture::ACOMPTE => $this->t('facture.titre_acompte'),
            (string) $facture->type === Facture::AVOIR => $this->t('facture.titre_avoir'),
            $this->solde($facture) => $this->t('facture.titre_solde'),
            default => $this->t('facture.titre'),
        };
    }

    /**
     * @param Facture $facture
     * @return string|null « Situation n° 1 sur devis n° DE2026-0036 », « sur devis n° ... », « sur la facture n° ... ».
     */
    private function sousTitre(Facture $facture): ?string
    {
        if ((string) $facture->type === Facture::AVOIR) {
            $numero = $facture->factureOrigine?->numero;

            return $numero ? $this->t('facture.sur_facture', ['numero' => (string) $numero]) : null;
        }

        $devis = (string) ($facture->devis?->numero ?? '');
        if ($devis === '') {
            return null;
        }
        if ((string) $facture->type === Facture::SITUATION && ! $this->solde($facture) && $facture->situation?->numero !== null) {
            return $this->t('facture.situation_sur_devis', ['rang' => (string) $facture->situation->numero, 'numero' => $devis]);
        }

        return $this->t('facture.sur_devis', ['numero' => $devis]);
    }

    /**
     * Les dates de l'en-tête : celle de la facture, son échéance, et la date des travaux.
     *
     * @param Facture $facture
     * @return list<array{nom: string, valeur: string}>
     */
    private function reperes(Facture $facture): array
    {
        $reperes = [];
        if ($facture->date_facture !== null) {
            $reperes[] = ['nom' => $this->t('date'), 'valeur' => $this->format->date($facture->date_facture)];
        }
        // Un avoir ne se paie pas : il n'a pas d'échéance.
        if ($facture->echeance_le !== null && (string) $facture->type !== Facture::AVOIR) {
            $reperes[] = ['nom' => $this->t('facture.echeance'), 'valeur' => $this->format->date($facture->echeance_le)];
        }
        // La date de la prestation : pour une situation, le jour où les travaux ont été constatés.
        if ((string) $facture->type === Facture::SITUATION && $facture->situation?->date_situation !== null) {
            $reperes[] = ['nom' => $this->t('facture.travaux_au'), 'valeur' => $this->format->date($facture->situation->date_situation)];
        }

        return $reperes;
    }

    /**
     * @return array{nom: string, lignes: list<string>}
     */
    private function blocEntreprise(): array
    {
        $e = $this->entreprise;

        return [
            'nom' => (string) $e->raison_sociale,
            'lignes' => $this->sansVides([
                $e->adresse,
                trim($e->code_postal . ' ' . $e->ville),
                $e->telephone ? $this->t('telephone') . ' ' . $e->telephone : null,
                $e->telephone_2 ? $this->t('telephone') . ' ' . $e->telephone_2 : null,
                $e->email,
                $e->site_web,
            ]),
        ];
    }

    /**
     * Le client : la copie figée à la validation ; pour un brouillon, la fiche du jour.
     *
     * @param Facture $facture
     * @param bool $brouillon
     * @return array<string, mixed>
     */
    private function client(Facture $facture, bool $brouillon): array
    {
        if (! $brouillon && is_array($facture->client_fige)) {
            return $facture->client_fige;
        }

        $client = $facture->client;
        if ($client === null) {
            return [];
        }
        $adresse = $client->adresses->first(function ($a): bool {
            $type = $a->type;

            return ($type instanceof \BackedEnum ? $type->value : $type) === 'facturation';
        });
        $type = $client->type;

        return [
            'nom' => $client->nomAffiche(),
            'type' => $type instanceof \BackedEnum ? $type->value : $type,
            'siret' => $client->siret,
            'tva_intra' => $client->tva_intra,
            'adresse_facturation' => $adresse === null ? null : [
                'ligne1' => $adresse->ligne1, 'ligne2' => $adresse->ligne2, 'code_postal' => $adresse->code_postal, 'ville' => $adresse->ville, 'pays' => $adresse->pays,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $client
     * @return list<string>
     */
    private function lignesClient(array $client): array
    {
        return $this->sansVides(array_merge(
            $this->lignesAdresse(is_array($client['adresse_facturation'] ?? null) ? $client['adresse_facturation'] : null),
            [
                ! empty($client['siret']) ? $this->t('identifiant_FR') . ' ' . $client['siret'] : null,
                ! empty($client['tva_intra']) ? $this->t('tva_intracom') . ' ' . $client['tva_intra'] : null,
            ]
        ));
    }

    /**
     * @param Facture $facture
     * @param bool $brouillon
     * @return array<string, mixed>|null
     */
    private function adresseChantier(Facture $facture, bool $brouillon): ?array
    {
        if (! $brouillon && is_array($facture->adresse_chantier_figee)) {
            return $facture->adresse_chantier_figee;
        }
        $adresse = $facture->chantier?->adresseChantier;

        return $adresse === null ? null : [
            'ligne1' => $adresse->ligne1, 'ligne2' => $adresse->ligne2, 'code_postal' => $adresse->code_postal, 'ville' => $adresse->ville, 'pays' => $adresse->pays,
        ];
    }

    /**
     * @param array<string, mixed>|null $adresse
     * @return list<string>
     */
    private function lignesAdresse(?array $adresse): array
    {
        if ($adresse === null) {
            return [];
        }

        return $this->sansVides([
            $adresse['ligne1'] ?? null,
            $adresse['ligne2'] ?? null,
            trim(($adresse['code_postal'] ?? '') . ' ' . ($adresse['ville'] ?? '')),
            ($adresse['pays'] ?? 'France') !== 'France' ? $adresse['pays'] : null,
        ]);
    }

    /**
     * Les lignes imprimées, par groupe.
     *
     * Acompte et avoir : une seule ligne. Situation : les lignes du marché,
     * le devis d'origine puis ses avenants, lot par lot, avec l'avancement
     * et le montant de la période.
     *
     * @param Facture $facture
     * @return list<array<string, mixed>>
     */
    private function groupes(Facture $facture): array
    {
        if ((string) $facture->type === Facture::ACOMPTE) {
            return [['libelle' => null, 'sous_total' => null, 'lignes' => [$this->ligneSimple(
                $this->t('facture.ligne_acompte', ['pct' => $this->format->pourcentage($facture->acompte_pct), 'numero' => (string) ($facture->devis?->numero ?? '')]),
                $facture->total_ht
            )]]];
        }
        if ((string) $facture->type === Facture::AVOIR) {
            return [['libelle' => null, 'sous_total' => null, 'lignes' => [$this->ligneSimple(
                $this->t('facture.ligne_avoir', ['numero' => (string) ($facture->factureOrigine?->numero ?? '')]),
                $facture->total_ht
            )]]];
        }
        if ($facture->situation === null) {
            return [];
        }

        $lignes = SituationLigne::query()->where('situation_id', $facture->situation->getKey())->orderBy('id')->get();
        $duDevis = LigneDevis::query()->whereIn('id', $lignes->pluck('ligne_devis_id')->all())->get()->keyBy('id');
        $devis = Devis::withTrashed()->whereIn('id', $lignes->pluck('devis_id')->unique()->all())->get()->keyBy('id');
        $lots = LotDevis::query()->whereIn('devis_id', $devis->keys()->all())->where('type', LotDevis::TYPE_LOT)->get()->keyBy('id');

        // Le devis d'origine d'abord, puis les avenants dans leur ordre.
        $ordreDevis = $devis->sortBy(fn (Devis $d): array => [(int) $d->getKey() === (int) $facture->devis_id ? 0 : 1, (int) ($d->rang_avenant ?? 0), (int) $d->getKey()])->values();

        $groupes = [];
        foreach ($ordreDevis as $unDevis) {
            $avenant = (int) $unDevis->getKey() === (int) $facture->devis_id ? null : ($unDevis->rang_avenant === null
                ? $this->t('avenant_sans_rang')
                : $this->t('avenant', ['rang' => (string) $unDevis->rang_avenant]));
            $siennes = $lignes->where('devis_id', $unDevis->getKey())
                ->sortBy(fn (SituationLigne $l): array => [(int) ($duDevis[$l->ligne_devis_id]->ordre ?? 0), (int) $l->ligne_devis_id])
                ->values();
            $sesLots = $lots->where('devis_id', $unDevis->getKey())->sortBy([['ordre', 'asc'], ['id', 'asc']])->values();

            $sansLot = $siennes->filter(fn (SituationLigne $l): bool => ! $sesLots->contains('id', $duDevis[$l->ligne_devis_id]->lot_id ?? null));
            if ($sansLot->isNotEmpty()) {
                $groupes[] = $this->groupe($avenant, $sansLot, $duDevis);
            }
            foreach ($sesLots as $lot) {
                $duLot = $siennes->filter(fn (SituationLigne $l): bool => (int) ($duDevis[$l->ligne_devis_id]->lot_id ?? 0) === (int) $lot->getKey());
                if ($duLot->isNotEmpty()) {
                    $groupes[] = $this->groupe(trim(($avenant === null ? '' : $avenant . ' — ') . $lot->libelle), $duLot, $duDevis);
                }
            }
        }

        return $groupes;
    }

    /**
     * Une ligne sans quantité ni prix unitaire : l'acompte, ou l'annulation d'une facture.
     *
     * @param string $libelle
     * @param float|int|string|null $montant
     * @return array<string, mixed>
     */
    private function ligneSimple(string $libelle, float|int|string|null $montant): array
    {
        return [
            'libelle' => $libelle, 'descriptif' => '', 'quantite' => '', 'unite' => '', 'prix_unitaire' => '',
            'marche' => '', 'avancement' => '', 'tva' => '', 'total' => $this->format->montant($montant),
        ];
    }

    /**
     * Un groupe de lignes d'une situation, avec son sous-total de la période.
     *
     * @param string|null $libelle
     * @param Collection<int, SituationLigne> $lignes
     * @param Collection<int, LigneDevis> $duDevis
     * @return array<string, mixed>
     */
    private function groupe(?string $libelle, Collection $lignes, Collection $duDevis): array
    {
        $periode = 0;
        $imprimees = [];
        foreach ($lignes as $ligne) {
            $source = $duDevis->get($ligne->ligne_devis_id);
            // Les montants enregistrés par la situation, en centimes, pour ne pas additionner des nombres à virgule.
            $centimes = (int) round(((float) $ligne->montant_cumul - (float) $ligne->montant_precedent) * 100);
            $periode += $centimes;
            $imprimees[] = [
                'libelle' => (string) ($source->libelle ?? $this->t('facture.ligne_inconnue')),
                // Texte mis en forme : nettoyé une seconde fois ici, écrit tel quel par la page.
                'descriptif' => $this->descriptifs && $source !== null ? TexteEnrichi::html($source->descriptif) : '',
                'quantite' => $source === null ? '' : $this->format->quantite($source->quantite),
                'unite' => (string) ($source->unite ?? ''),
                'prix_unitaire' => $source === null ? '' : $this->format->montant($source->prix_unitaire_ht),
                // Le montant de la ligne au marché, remises comprises.
                'marche' => $this->format->montant($ligne->montant_ligne),
                'avancement' => $this->avancement($ligne),
                'tva' => $this->format->pourcentage($ligne->taux_tva),
                'total' => $this->format->montant($centimes / 100),
            ];
        }

        return [
            'libelle' => $libelle,
            'lignes' => $imprimees,
            'sous_total' => $libelle === null ? null : [
                'libelle' => $this->t('sous_total', ['lot' => $libelle]),
                'montant' => $this->format->montant($periode / 100),
            ],
        ];
    }

    /**
     * Les lignes du bloc des totaux, dans l'ordre d'impression.
     *
     * @param Facture $facture
     * @return list<array{libelle: string, montant: string, classe: string}>
     */
    private function totaux(Facture $facture): array
    {
        $ligne = fn (string $libelle, float|int|string|null $montant, string $classe = ''): array => ['libelle' => $libelle, 'montant' => $this->format->montant($montant), 'classe' => $classe];
        $totaux = [];
        $type = (string) $facture->type;

        if ($type === Facture::SITUATION && $facture->situation !== null) {
            $situation = $facture->situation;
            $totaux[] = $ligne($this->t('facture.totaux.marche'), $situation->marche_ht);
            $totaux[] = $ligne($this->t('facture.totaux.cumul', ['pct' => $this->format->pourcentage($situation->avancement_pct)]), $situation->cumul_ht);
            if ((float) $situation->precedent_ht != 0.0) {
                $totaux[] = $ligne($this->t('facture.totaux.precedent'), -1 * (float) $situation->precedent_ht);
            }
            $totaux[] = $ligne($this->t('facture.totaux.periode'), $facture->travaux_ht);
            if ((float) $facture->acompte_deduit_ht != 0.0) {
                $totaux[] = $ligne($this->t('facture.totaux.acompte_deduit'), -1 * (float) $facture->acompte_deduit_ht);
            }
        }

        $totaux[] = $ligne($this->t('totaux.ht'), $facture->total_ht, 'ht');
        foreach ($this->tauxUtiles($facture) as $taux) {
            $totaux[] = $ligne($this->t('totaux.tva', [
                'taux' => $this->format->pourcentage($taux['taux'] ?? 0),
                'base' => $this->format->montant($taux['base_ht'] ?? 0),
            ]), $taux['tva'] ?? 0);
        }
        $totaux[] = $ligne($this->t('totaux.ttc'), $facture->total_ttc, 'ttc');

        // La retenue de garantie ne change pas le total : elle réduit ce qui est payable tout de suite.
        if ((float) $facture->retenue_montant != 0.0) {
            $totaux[] = $ligne($this->t('facture.totaux.retenue', ['pct' => $this->format->pourcentage($facture->retenue_pct)]), -1 * (float) $facture->retenue_montant);
            $totaux[] = $ligne(
                $this->t($type === Facture::AVOIR ? 'facture.totaux.net_avoir' : 'facture.totaux.net'),
                round((float) $facture->total_ttc - (float) $facture->retenue_montant, 2),
                'net'
            );
        }

        return $totaux;
    }

    /**
     * Le détail de la TVA d'une facture de situation qui déduit un acompte :
     * les travaux, l'acompte déduit, et ce qui reste, taux par taux.
     *
     * @param Facture $facture
     * @return list<array<string, string>>
     */
    private function detailTva(Facture $facture): array
    {
        if ((string) $facture->type !== Facture::SITUATION || (float) $facture->acompte_deduit_ht == 0.0) {
            return [];
        }
        $detail = [];
        foreach ($this->tauxUtiles($facture) as $taux) {
            $detail[] = [
                'taux' => $this->format->pourcentage($taux['taux'] ?? 0),
                'travaux_ht' => $this->format->montant($taux['travaux_ht'] ?? 0),
                'travaux_tva' => $this->format->montant($taux['travaux_tva'] ?? 0),
                'acompte_ht' => $this->format->montant($this->moins($taux['acompte_deduit_ht'] ?? 0)),
                'acompte_tva' => $this->format->montant($this->moins($taux['acompte_deduit_tva'] ?? 0)),
                'base_ht' => $this->format->montant($taux['base_ht'] ?? 0),
                'tva' => $this->format->montant($taux['tva'] ?? 0),
            ];
        }

        return $detail;
    }

    /**
     * Les deux pages HTML de l'état des règlements (lot D2). Ce document ne
     * remplace pas la facture : il dit ce qui est payé et ce qui reste, au
     * jour de la demande.
     *
     * @param Facture $facture Émise ou payée, avec ses paiements.
     * @return array{corps: string, pied: string}
     */
    public function pagesEtat(Facture $facture): array
    {
        $donnees = $this->donneesEtat($facture);

        return [
            'corps' => view('pdf.etat-reglements', $donnees)->render(),
            'pied' => view('pdf.pied', $donnees)->render(),
        ];
    }

    /**
     * @param Facture $facture
     * @return string
     */
    public function nomDeFichierEtat(Facture $facture): string
    {
        $numero = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $facture->numero);

        return $this->t('facture.etat.fichier') . '-' . trim((string) $numero, '-') . '.pdf';
    }

    /**
     * Tout ce que la page de l'état des règlements affiche, déjà mis en forme.
     *
     * @param Facture $facture
     * @return array<string, mixed>
     */
    public function donneesEtat(Facture $facture): array
    {
        $client = $this->client($facture, false);
        $chantier = $facture->chantier;
        $jour = AutomatisationsDevis::aujourdhui();

        // Les paiements actifs seulement : un paiement annulé ne compte pas.
        $reglements = [];
        foreach ($facture->paiements->where('statut', Paiement::ACTIF) as $paiement) {
            $reglements[] = [
                'date' => $this->format->date($paiement->date_paiement),
                'mode' => $this->t('facture.etat.modes.' . $paiement->mode),
                'reference' => (string) $paiement->reference,
                'montant' => $this->format->montant($paiement->montant),
            ];
        }

        // En centimes. Le reste exigible ne compte pas une retenue de garantie qui n'est pas encore libérée.
        $total = GestionSituations::cts($facture->total_ttc);
        $regle = GestionSituations::cts($facture->montant_regle);
        $resteDu = max(0, $total - $regle);
        $exigible = min($resteDu, GestionReglements::resteExigible($facture));
        $retenue = $resteDu - $exigible;

        $ligne = fn (string $cle, int $centimes, string $classe = ''): array => ['libelle' => $this->t('facture.etat.' . $cle), 'montant' => $this->format->montant($centimes / 100), 'classe' => $classe];
        $totaux = [$ligne('total', $total, 'ht'), $ligne('regle', $regle)];
        if ($retenue > 0) {
            $totaux[] = $ligne('retenue', $retenue);
        }
        $totaux[] = $ligne('reste', $exigible, 'ttc');

        return [
            'langue' => $this->langue,
            't' => (array) trans('documents', [], $this->langue),
            'logo' => $this->logo,
            'entreprise' => $this->blocEntreprise(),
            'titre' => $this->t('facture.etat.titre'),
            'sous_titre' => $this->t('facture.etat.au', ['date' => $this->format->date($jour)]),
            'reperes' => array_values(array_filter([
                ['nom' => $this->t('facture.etat.facture'), 'valeur' => (string) $facture->numero],
                $facture->date_facture === null ? null : ['nom' => $this->t('facture.etat.date_facture'), 'valeur' => $this->format->date($facture->date_facture)],
                $facture->echeance_le === null ? null : ['nom' => $this->t('facture.echeance'), 'valeur' => $this->format->date($facture->echeance_le)],
            ])),
            'client' => ['nom' => (string) ($client['nom'] ?? ''), 'lignes' => $this->lignesClient($client)],
            'chantier' => $this->lignesAdresse($this->adresseChantier($facture, false)),
            'objet' => $chantier === null ? '' : trim($chantier->numero . ' — ' . $chantier->titre, ' —'),
            'reglements' => $reglements,
            'totaux' => $totaux,
            // « Acquittée » seulement si la facture est payée en entier.
            'acquittee' => (string) $facture->statut === Facture::PAYEE && $facture->payee_le !== null
                ? $this->t('facture.etat.acquittee', ['date' => $this->format->date($facture->payee_le)])
                : null,
            'avis' => $this->t('facture.etat.avis', ['numero' => (string) $facture->numero]),
            'pied' => $this->pied(),
        ];
    }

    /**
     * L'avancement d'une ligne. Si la ligne avait déjà avancé à la situation
     * précédente, les deux pourcentages sont imprimés (« 50 % → 100 % ») :
     * le client voit d'où vient le montant de la période.
     *
     * @param SituationLigne $ligne
     * @return string
     */
    private function avancement(SituationLigne $ligne): string
    {
        $avant = round((float) $ligne->pourcentage_precedent, 2);
        $apres = round((float) $ligne->pourcentage, 2);
        if ($avant != 0.0 && $avant != $apres) {
            return $this->t('facture.avancement_de_a', ['avant' => $this->format->pourcentage($avant), 'apres' => $this->format->pourcentage($apres)]);
        }

        return $this->format->pourcentage($apres);
    }

    /**
     * Les taux de TVA à imprimer : un taux sans travaux, sans base et sans TVA
     * n'apporte rien. Si tous sont à zéro, ils sont tous gardés.
     *
     * @param Facture $facture
     * @return list<array<string, mixed>>
     */
    private function tauxUtiles(Facture $facture): array
    {
        $tous = array_values($facture->detail_tva ?? []);
        $utiles = array_values(array_filter($tous, function (array $taux): bool {
            foreach (['travaux_ht', 'acompte_deduit_ht', 'base_ht', 'tva'] as $cle) {
                if (round((float) ($taux[$cle] ?? 0), 2) != 0.0) {
                    return true;
                }
            }

            return false;
        }));

        return $utiles === [] ? $tous : $utiles;
    }

    /**
     * L'opposé d'un montant, sans jamais donner « -0,00 ».
     *
     * @param float|int|string|null $montant
     * @return float
     */
    private function moins(float|int|string|null $montant): float
    {
        $valeur = round((float) $montant, 2);

        return $valeur == 0.0 ? 0.0 : -$valeur;
    }

    /**
     * Les mentions imprimées sous les totaux.
     *
     * @param Facture $facture
     * @param array<string, mixed> $client
     * @return list<array{titre: string, textes: list<string>}>
     */
    private function mentions(Facture $facture, array $client): array
    {
        $mentions = [];
        $avoir = (string) $facture->type === Facture::AVOIR;
        $particulier = ($client['type'] ?? null) === TypeClient::Particulier->value;

        if ($avoir && trim((string) $facture->motif) !== '') {
            $mentions[] = ['titre' => $this->t('facture.mentions.titre_motif'), 'textes' => [trim((string) $facture->motif)]];
        }

        // TVA : régime particulier de l'entreprise.
        if (in_array($this->entreprise->regime_tva, ['franchise', 'autoliquidation', 'association'], true)) {
            $mentions[] = ['titre' => $this->t('mentions.titre_tva'), 'textes' => [$this->t('mentions.tva_' . $this->entreprise->regime_tva)]];
        }

        $decennale = $this->assurances->first(fn (Assurance $a): bool => $a->type === Assurance::DECENNALE);
        if ($decennale !== null) {
            $mentions[] = ['titre' => $this->t('mentions.titre_assurance'), 'textes' => $this->sansVides([
                $this->t('mentions.decennale', ['assureur' => (string) $decennale->assureur, 'numero' => (string) $decennale->numero_contrat]),
                trim((string) $decennale->zone) !== '' ? $this->t('mentions.decennale_zone', ['zone' => (string) $decennale->zone]) : null,
            ])];
        }

        // Un avoir ne se paie pas : il ne porte pas les conditions de règlement.
        if (! $avoir) {
            $c = $this->conditions;
            $reglement = [];
            if ($facture->echeance_le !== null) {
                $reglement[] = $this->t('facture.mentions.echeance', ['date' => $this->format->date($facture->echeance_le)]);
            }
            if (! empty($c->modes)) {
                $reglement[] = $this->t('mentions.modes', ['modes' => implode(', ', array_map(fn (string $mode): string => $this->t('mentions.mode_' . $mode), $c->modes))]);
            }
            if (in_array('cheque', $c->modes ?? [], true) && trim((string) $c->ordre_cheque) !== '') {
                $reglement[] = $this->t('mentions.ordre_cheque', ['ordre' => (string) $c->ordre_cheque]);
            }
            // Sur une facture, l'IBAN sert à payer : il est imprimé dès que l'entreprise accepte le virement.
            if (in_array('virement', $c->modes ?? [], true) && trim((string) $c->iban) !== '') {
                $reglement[] = $this->t(trim((string) $c->bic) !== '' ? 'mentions.virement_bic' : 'mentions.virement', [
                    'iban' => trim(chunk_split(strtoupper((string) preg_replace('/\s+/', '', (string) $c->iban)), 4, ' ')),
                    'bic' => trim((string) $c->bic),
                ]);
            }
            if ($c->taux_penalites !== null) {
                $reglement[] = $this->t('mentions.penalites', ['taux' => $this->format->pourcentage($c->taux_penalites)]);
            }
            // L'indemnité forfaitaire ne concerne qu'un client professionnel.
            if ($c->indemnite_recouvrement !== null && ! $particulier && ($client['type'] ?? null) !== null) {
                $reglement[] = $this->t('mentions.indemnite', ['montant' => $this->format->montant($c->indemnite_recouvrement)]);
            }
            if (trim((string) $c->mention_escompte) !== '') {
                $reglement[] = (string) $c->mention_escompte;
            }
            if ((float) $facture->retenue_montant != 0.0) {
                $reglement[] = $this->t('facture.mentions.retenue', [
                    'pct' => $this->format->pourcentage($facture->retenue_pct),
                    'base' => $this->t(($facture->retenue_base ?: 'ttc') === 'ht' ? 'facture.mentions.base_ht' : 'facture.mentions.base_ttc'),
                    'montant' => $this->format->montant($facture->retenue_montant),
                ]);
            }
            if ($reglement !== []) {
                $mentions[] = ['titre' => $this->t('mentions.titre_reglement'), 'textes' => $reglement];
            }
        }

        // Médiateur de la consommation : pour un client particulier seulement.
        $e = $this->entreprise;
        if ($particulier && trim((string) $e->mediateur_nom) !== '') {
            $mentions[] = ['titre' => $this->t('mentions.titre_mediateur'), 'textes' => [
                $this->t('mentions.mediateur', ['coordonnees' => implode(', ', $this->sansVides([$e->mediateur_nom, $e->mediateur_adresse, $e->mediateur_site]))]),
            ]];
        }

        return $mentions;
    }

    /**
     * Mentions légales du pied de page, les mêmes que sur le devis.
     *
     * @return list<string>
     */
    private function pied(): array
    {
        $e = $this->entreprise;
        $forme = trim((string) $e->forme_juridique);
        if ($e->capital !== null) {
            $forme = trim($forme . ' ' . $this->t('capital', ['montant' => $this->format->montant($e->capital)]));
        }
        $cleIdentifiant = 'identifiant_' . $e->pays;
        $libelleIdentifiant = trans()->has('documents.' . $cleIdentifiant, $this->langue) ? $this->t($cleIdentifiant) : $this->t('identifiant');

        return $this->sansVides([
            $e->raison_sociale,
            $forme,
            $e->identifiant ? $libelleIdentifiant . ' ' . $e->identifiant : null,
            $e->registre,
            $e->code_ape ? $this->t('code_ape') . ' ' . $e->code_ape : null,
            $e->tva_intracom ? $this->t('tva_intracom') . ' ' . $e->tva_intracom : null,
        ]);
    }

    /**
     * @param array<int, mixed> $valeurs
     * @return list<string> Les valeurs non vides, en texte.
     */
    private function sansVides(array $valeurs): array
    {
        return array_values(array_filter(array_map(fn ($v): string => trim((string) $v), $valeurs), fn (string $v): bool => $v !== ''));
    }
}
