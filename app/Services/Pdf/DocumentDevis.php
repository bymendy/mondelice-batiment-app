<?php

namespace App\Services\Pdf;

use App\Enums\TypeClient;
use App\Models\Adresse;
use App\Models\Assurance;
use App\Models\Client;
use App\Models\ConditionsReglement;
use App\Models\Devis;
use App\Models\Entreprise;
use App\Models\LigneDevis;
use App\Models\LotDevis;
use App\Services\Devis\CalculTotauxDevis;
use App\Services\Devis\StatutsDevis;
use App\Services\Entreprise\BlocsTexte;
use App\Services\Entreprise\Cgv;
use App\Services\Entreprise\LabelsEntreprise;
use App\Services\Entreprise\LogoEntreprise;
use App\Services\Entreprise\ProfilEntreprise;
use App\Support\FormatDocument;
use App\Support\TexteEnrichi;
use Illuminate\Support\Collection;

/**
 * Le devis tel qu'il est imprimé pour le client (lot P2, règles du 6 décembre 2026).
 *
 * Cette classe prépare tout ce que la page affiche : les textes viennent du
 * fichier de traduction `documents`, dans la langue de l'entreprise ; les
 * montants et les dates passent par FormatDocument. La page ne calcule rien.
 *
 * Jamais imprimés : prix de revient, marges, sous-détail, prix d'achat, notes
 * internes. L'IBAN n'est imprimé que si l'entreprise accepte le virement et
 * demande un acompte à la commande (décision du 8 décembre 2026).
 *
 * Lot P3a : commentaire au client, « Nos engagements », mentions libres,
 * gestion des déchets, médiateur de la consommation (client particulier) et
 * labels de l'entreprise. Un bloc vide n'est pas imprimé.
 *
 * Lot P3b : l'acompte est celui du devis, à défaut celui de l'entreprise ;
 * les conditions générales sont imprimées en annexe, sur une nouvelle page,
 * avec les seules clauses qui visent le client du devis.
 *
 * Un profil d'entreprise incomplet n'empêche pas de produire le PDF : les
 * mentions qui manquent ne sont simplement pas écrites (le blocage viendra
 * à l'envoi, lot P4).
 */
final class DocumentDevis
{
    private FormatDocument $format;

    private string $langue;

    /**
     * @param Entreprise $entreprise
     * @param ConditionsReglement $conditions
     * @param Collection<int, Assurance> $assurances
     * @param string|null $logo Logo prêt pour la page (« data:image/png;base64,... »).
     * @param array<string, array{contenu: string, position: string}> $blocs Blocs de texte de l'entreprise, par type.
     * @param list<array{nom: string, numero: string|null, visuel: string|null}> $labels Labels à imprimer.
     * @param array{version: int, clauses: array<int, array<string, mixed>>}|null $cgv Conditions générales en vigueur.
     */
    public function __construct(
        private Entreprise $entreprise,
        private ConditionsReglement $conditions,
        private Collection $assurances,
        private ?string $logo = null,
        private array $blocs = [],
        private array $labels = [],
        private ?array $cgv = null,
    ) {
        $this->format = FormatDocument::pour($entreprise);
        // Une langue sans fichier de traduction retombe sur le français.
        $langue = (string) ($entreprise->langue ?: 'fr');
        $this->langue = trans()->has('documents.devis', $langue, false) ? $langue : 'fr';
    }

    /**
     * Document de l'entreprise courante.
     *
     * @return self
     */
    public static function courant(): self
    {
        return new self(ProfilEntreprise::entreprise(), ProfilEntreprise::conditions(), ProfilEntreprise::assurances(), LogoEntreprise::pourDocument(), BlocsTexte::tous(), LabelsEntreprise::pourDocument(), self::cgvCourantes());
    }

    /**
     * @return array{version: int, clauses: array<int, array<string, mixed>>}|null Rien si l'entreprise n'a pas de conditions générales.
     */
    private static function cgvCourantes(): ?array
    {
        $version = Cgv::courante();

        return $version === null ? null : ['version' => $version->version, 'clauses' => $version->clauses ?? []];
    }

    /**
     * Les deux pages HTML envoyées au moteur de PDF.
     *
     * @param Devis $devis Devis avec ses relations chargées (client et adresses, adresse du chantier, parent, lots, lignes, remises).
     * @return array{corps: string, pied: string}
     */
    public function pages(Devis $devis): array
    {
        $donnees = $this->donnees($devis);

        return [
            'corps' => view('pdf.devis', $donnees)->render(),
            'pied' => view('pdf.pied', $donnees)->render(),
        ];
    }

    /**
     * Nom du fichier proposé au téléchargement.
     *
     * @param Devis $devis
     * @return string
     */
    public function nomDeFichier(Devis $devis): string
    {
        $type = $this->t($devis->devis_parent_id === null ? 'fichier_devis' : 'fichier_avenant');
        $numero = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($devis->numero ?: $this->t('brouillon')));

        return $type . '-' . trim((string) $numero, '-') . '.pdf';
    }

    /**
     * Tout ce que la page affiche, déjà mis en forme.
     *
     * @param Devis $devis
     * @return array<string, mixed>
     */
    public function donnees(Devis $devis): array
    {
        $lignes = $devis->lignes->sortBy([['ordre', 'asc'], ['id', 'asc']])->values();
        $detail = (new CalculTotauxDevis())->calculer($lignes, $devis->deductions->sortBy([['ordre', 'asc'], ['id', 'asc']])->values());
        $client = $devis->client;

        return [
            'langue' => $this->langue,
            't' => (array) trans('documents', [], $this->langue),
            'brouillon' => in_array((string) $devis->statut, StatutsDevis::BROUILLON, true),
            'logo' => $this->logo,
            'entreprise' => $this->blocEntreprise(),
            'titre' => $this->titre($devis),
            'sous_titre' => $this->sousTitre($devis),
            'numero' => $devis->numero ?: $this->t('non_numerote'),
            'date' => $this->format->date($devis->date_devis),
            'validite' => $this->format->date($devis->date_expiration),
            'objet' => (string) $devis->titre,
            // Texte mis en forme : nettoyé une seconde fois ici, écrit tel quel par la page.
            'commentaire' => TexteEnrichi::html($devis->commentaire_client),
            'engagements' => $this->engagements($devis),
            'labels' => $this->labels,
            'cgv' => $this->annexeCgv($devis, $client),
            'client' => $this->blocClient($client),
            'chantier' => $this->blocChantier($devis, $client),
            'groupes' => $this->groupes($devis, $lignes, $detail),
            'avec_remise' => $lignes->contains(fn (LigneDevis $l): bool => (float) $l->remise_pct != 0.0),
            'totaux' => $this->totaux($detail, $devis),
            'mentions' => $this->mentions($lignes, $client, $devis),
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
     * @param Devis $devis
     * @return string « Devis » ou « Avenant n° 2 ».
     */
    private function titre(Devis $devis): string
    {
        if ($devis->devis_parent_id === null) {
            return $this->t('devis');
        }

        return $devis->rang_avenant === null
            ? $this->t('avenant_sans_rang')
            : $this->t('avenant', ['rang' => (string) $devis->rang_avenant]);
    }

    /**
     * @param Devis $devis
     * @return string|null « au devis n° ... » pour un avenant, « Version 2 » pour une nouvelle version.
     */
    private function sousTitre(Devis $devis): ?string
    {
        if ($devis->devis_parent_id !== null) {
            $numero = $devis->parent?->numero;

            return $numero ? $this->t('au_devis', ['numero' => (string) $numero]) : null;
        }

        return $devis->rang_version !== null && $devis->rang_version > 1
            ? $this->t('version', ['rang' => (string) $devis->rang_version])
            : null;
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
     * @param Client|null $client
     * @return array{nom: string, lignes: list<string>}
     */
    private function blocClient(?Client $client): array
    {
        if ($client === null) {
            return ['nom' => '', 'lignes' => []];
        }

        $facturation = $this->facturation($client);

        return [
            'nom' => $client->nomAffiche(),
            'lignes' => $this->sansVides(array_merge(
                $facturation === null ? [] : $this->lignesAdresse($facturation),
                [
                    $client->siret ? $this->t('identifiant_FR') . ' ' . $client->siret : null,
                    $client->tva_intra ? $this->t('tva_intracom') . ' ' . $client->tva_intra : null,
                ]
            )),
        ];
    }

    /**
     * @param Devis $devis
     * @param Client|null $client
     * @return list<string>|null Rien si le devis n'a pas d'adresse de chantier.
     */
    private function blocChantier(Devis $devis, ?Client $client): ?array
    {
        $chantier = $devis->adresseChantier;
        if ($chantier === null) {
            return null;
        }

        $lignes = $this->lignesAdresse($chantier);
        $facturation = $client === null ? null : $this->facturation($client);
        if ($facturation !== null && $lignes === $this->lignesAdresse($facturation)) {
            return [$this->t('chantier_identique')];
        }

        return $lignes;
    }

    /**
     * @param Client $client
     * @return Adresse|null L'adresse de facturation du client.
     */
    private function facturation(Client $client): ?Adresse
    {
        return $client->adresses->first(function (Adresse $adresse): bool {
            $type = $adresse->type;

            return ($type instanceof \BackedEnum ? $type->value : $type) === 'facturation';
        });
    }

    /**
     * @param Adresse $adresse
     * @return list<string>
     */
    private function lignesAdresse(Adresse $adresse): array
    {
        return $this->sansVides([
            $adresse->ligne1,
            $adresse->ligne2,
            trim($adresse->code_postal . ' ' . $adresse->ville),
            $adresse->pays !== 'France' ? $adresse->pays : null,
        ]);
    }

    /**
     * Les lignes, rangées par lot : d'abord les lignes sans lot, puis chaque lot dans son ordre.
     *
     * @param Devis $devis
     * @param Collection<int, LigneDevis> $lignes
     * @param array<string, mixed> $detail Résultat de CalculTotauxDevis.
     * @return list<array<string, mixed>>
     */
    private function groupes(Devis $devis, Collection $lignes, array $detail): array
    {
        $libelles = $devis->lots->pluck('libelle', 'id');
        $lots = $devis->lots->where('type', LotDevis::TYPE_LOT)->sortBy([['ordre', 'asc'], ['id', 'asc']])->values();
        $sousTotaux = collect($detail['par_lot'])->mapWithKeys(fn (array $lot): array => [(string) ($lot['lot_id'] ?? '') => $lot['total_ht']]);
        $remises = collect($detail['remises']['detail'])->whereNotNull('lot_id')->groupBy('lot_id');
        $calcul = new CalculTotauxDevis();

        $ligne = fn (LigneDevis $l): array => [
            'libelle' => (string) $l->libelle,
            // Texte mis en forme : nettoyé une seconde fois ici, écrit tel quel par la page.
            'descriptif' => TexteEnrichi::html($l->descriptif),
            'dtu' => $l->dtu_reference ? $this->t('reference_dtu', ['dtu' => (string) $l->dtu_reference]) : null,
            'emplacement' => $l->emplacement_id !== null && $libelles->has($l->emplacement_id)
                ? $this->t('emplacement', ['libelle' => (string) $libelles[$l->emplacement_id]])
                : null,
            'quantite' => $this->format->quantite($l->quantite),
            'unite' => (string) $l->unite,
            'prix_unitaire' => $this->format->montant($l->prix_unitaire_ht),
            'remise' => (float) $l->remise_pct != 0.0 ? $this->format->pourcentage($l->remise_pct) : '',
            'tva' => $this->format->pourcentage($l->taux_tva),
            // Total de la ligne après sa remise : même calcul que les totaux du devis.
            'total' => $this->format->montant($calcul->calculer([$l])['total_ht']),
        ];

        $groupes = [];
        $sansLot = $lignes->filter(fn (LigneDevis $l): bool => $l->lot_id === null || ! $lots->contains('id', $l->lot_id));
        if ($sansLot->isNotEmpty()) {
            $groupes[] = ['libelle' => null, 'lignes' => $sansLot->map($ligne)->values()->all(), 'remises' => [], 'sous_total' => null];
        }

        foreach ($lots as $lot) {
            $duLot = $lignes->where('lot_id', $lot->id);
            if ($duLot->isEmpty()) {
                continue;
            }
            $groupes[] = [
                'libelle' => (string) $lot->libelle,
                'lignes' => $duLot->map($ligne)->values()->all(),
                'remises' => collect($remises->get($lot->id, []))->map(fn (array $r): array => [
                    'libelle' => $this->libelleRemise($r),
                    'montant' => $this->format->montant(-1 * (float) $r['montant']),
                ])->values()->all(),
                'sous_total' => [
                    'libelle' => $this->t('sous_total', ['lot' => (string) $lot->libelle]),
                    'montant' => $this->format->montant($sousTotaux->get((string) $lot->id, 0)),
                ],
            ];
        }

        return $groupes;
    }

    /**
     * @param array<string, mixed> $remise Une ligne de `remises.detail`.
     * @return string « Geste commercial (10 %) ».
     */
    private function libelleRemise(array $remise): string
    {
        return $remise['type'] === 'pourcentage'
            ? sprintf('%s (%s)', $remise['libelle'], $this->format->pourcentage($remise['valeur']))
            : (string) $remise['libelle'];
    }

    /**
     * @param array<string, mixed> $detail Résultat de CalculTotauxDevis.
     * @param Devis $devis
     * @return array<string, mixed>
     */
    private function totaux(array $detail, Devis $devis): array
    {
        $avant = [];
        if ((float) $detail['total_remises'] != 0.0) {
            $avant[] = ['libelle' => $this->t('totaux.brut'), 'montant' => $this->format->montant($detail['total_ht_brut'])];
            foreach (['lignes' => 'totaux.remises_lignes', 'lots' => 'totaux.remises_lots'] as $cle => $libelle) {
                if ((float) $detail['remises'][$cle] != 0.0) {
                    $avant[] = ['libelle' => $this->t($libelle), 'montant' => $this->format->montant(-1 * (float) $detail['remises'][$cle])];
                }
            }
            foreach ($detail['remises']['detail'] as $remise) {
                if ($remise['lot_id'] === null) {
                    $avant[] = ['libelle' => $this->libelleRemise($remise), 'montant' => $this->format->montant(-1 * (float) $remise['montant'])];
                }
            }
        }

        $acompte = null;
        $pct = $this->acompte($devis);
        if ($pct > 0 && (float) $detail['total_ttc'] > 0) {
            $acompte = [
                'libelle' => $this->t('totaux.acompte', ['pct' => $this->format->pourcentage($pct)]),
                'montant' => $this->format->montant(round((float) $detail['total_ttc'] * $pct / 100, 2)),
            ];
        }

        return [
            'avant' => $avant,
            'ht' => ['libelle' => $this->t('totaux.ht'), 'montant' => $this->format->montant($detail['total_ht'])],
            'tva' => array_map(fn (array $taux): array => [
                'libelle' => $this->t('totaux.tva', ['taux' => $this->format->pourcentage($taux['taux']), 'base' => $this->format->montant($taux['base_ht'])]),
                'montant' => $this->format->montant($taux['tva']),
            ], $detail['par_taux']),
            'ttc' => ['libelle' => $this->t('totaux.ttc'), 'montant' => $this->format->montant($detail['total_ttc'])],
            'acompte' => $acompte,
        ];
    }

    /**
     * Mentions imprimées sous les totaux : TVA, assurance, règlement.
     *
     * @param Collection<int, LigneDevis> $lignes
     * @param Client|null $client
     * @param Devis $devis
     * @return list<array{titre: string, textes: list<string>}>
     */
    private function mentions(Collection $lignes, ?Client $client, Devis $devis): array
    {
        $mentions = [];

        // TVA : régime particulier de l'entreprise, puis taux réduit s'il y en a un sur le devis.
        $tva = [];
        if (in_array($this->entreprise->regime_tva, ['franchise', 'autoliquidation', 'association'], true)) {
            $tva[] = $this->t('mentions.tva_' . $this->entreprise->regime_tva);
        }
        if ($this->entreprise->pays === 'FR' && $lignes->contains(fn (LigneDevis $l): bool => (float) $l->taux_tva > 0 && (float) $l->taux_tva < 20)) {
            $tva[] = $this->t('mentions.tva_reduite');
        }
        if ($tva !== []) {
            $mentions[] = ['titre' => $this->t('mentions.titre_tva'), 'textes' => $tva];
        }

        $decennale = $this->assurances->first(fn (Assurance $a): bool => $a->type === Assurance::DECENNALE);
        if ($decennale !== null) {
            $mentions[] = ['titre' => $this->t('mentions.titre_assurance'), 'textes' => $this->sansVides([
                $this->t('mentions.decennale', ['assureur' => (string) $decennale->assureur, 'numero' => (string) $decennale->numero_contrat]),
                trim((string) $decennale->zone) !== '' ? $this->t('mentions.decennale_zone', ['zone' => (string) $decennale->zone]) : null,
            ])];
        }

        $c = $this->conditions;
        $reglement = [];
        if (! empty($c->modes)) {
            $reglement[] = $this->t('mentions.modes', ['modes' => implode(', ', array_map(fn (string $mode): string => $this->t('mentions.mode_' . $mode), $c->modes))]);
        }
        if (in_array('cheque', $c->modes ?? [], true) && trim((string) $c->ordre_cheque) !== '') {
            $reglement[] = $this->t('mentions.ordre_cheque', ['ordre' => (string) $c->ordre_cheque]);
        }
        $acompte = $this->acompte($devis);
        if ($acompte > 0) {
            $reglement[] = $this->t('mentions.acompte', ['pct' => $this->format->pourcentage($acompte)]);
        }
        // Tâche 3.14, lot C : la retenue de garantie n'existe que si le devis la prévoit.
        if ((float) $devis->retenue_garantie_pct > 0) {
            $reglement[] = $this->t('mentions.retenue_garantie', [
                'pct' => $this->format->pourcentage($devis->retenue_garantie_pct),
                'base' => ($c->retenue_garantie_base ?: 'ttc') === 'ht' ? 'hors taxes' : 'toutes taxes comprises',
            ]);
        }
        // L'IBAN sert à payer l'acompte par virement : sans virement ou sans acompte, il n'est pas imprimé.
        if (in_array('virement', $c->modes ?? [], true) && $acompte > 0 && trim((string) $c->iban) !== '') {
            $reglement[] = $this->t(trim((string) $c->bic) !== '' ? 'mentions.virement_bic' : 'mentions.virement', [
                'iban' => trim(chunk_split(strtoupper((string) preg_replace('/\s+/', '', (string) $c->iban)), 4, ' ')),
                'bic' => trim((string) $c->bic),
            ]);
        }
        if ($c->delai_jours !== null) {
            $reglement[] = $c->delai_jours === 0
                ? $this->t('mentions.delai_reception')
                : $this->t($c->type_delai === 'fin_de_mois' ? 'mentions.delai_fin_de_mois' : 'mentions.delai_net', ['jours' => (string) $c->delai_jours]);
        }
        if ($c->taux_penalites !== null) {
            $reglement[] = $this->t('mentions.penalites', ['taux' => $this->format->pourcentage($c->taux_penalites)]);
        }
        if ($c->indemnite_recouvrement !== null && $client !== null && $client->type !== TypeClient::Particulier) {
            $reglement[] = $this->t('mentions.indemnite', ['montant' => $this->format->montant($c->indemnite_recouvrement)]);
        }
        if (trim((string) $c->mention_escompte) !== '') {
            $reglement[] = (string) $c->mention_escompte;
        }
        if ($reglement !== []) {
            $mentions[] = ['titre' => $this->t('mentions.titre_reglement'), 'textes' => $reglement];
        }

        // Gestion des déchets : quantité et coût du devis, puis le texte du devis ou, à défaut, celui de l'entreprise.
        $dechets = [];
        if ($devis->dechets_quantite !== null) {
            $dechets[] = $this->t('mentions.dechets_quantite', [
                'quantite' => $this->format->nombre($devis->dechets_quantite),
                'unite' => $this->t('mentions.dechets_unite_' . ($devis->dechets_unite ?: 'm3')),
            ]);
        }
        if ($devis->dechets_cout_ht !== null) {
            $dechets[] = $this->t('mentions.dechets_cout', ['montant' => $this->format->montant($devis->dechets_cout_ht)]);
        }
        $texteDechets = trim((string) $devis->dechets_texte) !== '' ? trim((string) $devis->dechets_texte) : $this->bloc('dechets');
        if ($texteDechets !== '') {
            $dechets[] = $texteDechets;
        }
        if ($dechets !== []) {
            $mentions[] = ['titre' => $this->t('mentions.titre_dechets'), 'textes' => $dechets];
        }

        // Médiateur de la consommation : pour un client particulier seulement.
        $e = $this->entreprise;
        if ($client !== null && $client->type === TypeClient::Particulier && trim((string) $e->mediateur_nom) !== '') {
            $mentions[] = ['titre' => $this->t('mentions.titre_mediateur'), 'textes' => [
                $this->t('mentions.mediateur', ['coordonnees' => implode(', ', $this->sansVides([$e->mediateur_nom, $e->mediateur_adresse, $e->mediateur_site]))]),
            ]];
        }

        // Mentions libres de l'entreprise, si le devis les affiche.
        if ($devis->mentions_libres_visible !== false && $this->bloc('mentions_libres') !== '') {
            // Seule mention mise en forme : les autres sont du texte simple, échappé par la page.
            $mentions[] = ['titre' => $this->t('mentions.titre_libres'), 'textes' => [TexteEnrichi::html($this->bloc('mentions_libres'))], 'riche' => true];
        }

        return $mentions;
    }

    /**
     * Acompte du devis, en pour cent : celui du devis s'il est réglé, sinon celui de l'entreprise.
     * Les totaux, les mentions, l'IBAN et les conditions générales lisent cette même valeur.
     *
     * @param Devis $devis
     * @return float Zéro : pas d'acompte.
     */
    private function acompte(Devis $devis): float
    {
        return (float) ($devis->acompte_pct ?? $this->conditions->acompte_pct ?? 0);
    }

    /**
     * Conditions générales à imprimer en annexe, ou rien si l'entreprise n'en a pas
     * ou si ce devis ne les joint pas.
     *
     * @param Devis $devis
     * @param Client|null $client
     * @return array{titre: string, version: string, accord: string, clauses: list<array{titre: string|null, texte: string}>}|null
     */
    private function annexeCgv(Devis $devis, ?Client $client): ?array
    {
        if ($this->cgv === null || $devis->cgv_jointes === false) {
            return null;
        }

        $clauses = Cgv::pourClient(
            $this->cgv['clauses'],
            $client,
            Cgv::valeurs($this->entreprise, $this->conditions, $devis, $this->langue),
            $this->t('cgv.a_completer')
        );
        if ($clauses === []) {
            return null;
        }

        return [
            'titre' => $this->t('cgv.titre'),
            'version' => $this->t('cgv.version', ['version' => (string) $this->cgv['version']]),
            'accord' => $this->t('cgv.accord', ['version' => (string) $this->cgv['version']]),
            'clauses' => $clauses,
        ];
    }

    /**
     * @param string $type engagements, mentions_libres ou dechets.
     * @return string Le texte du bloc de l'entreprise, vide s'il n'est pas écrit.
     */
    private function bloc(string $type): string
    {
        return trim((string) ($this->blocs[$type]['contenu'] ?? ''));
    }

    /**
     * @param Devis $devis
     * @return array{texte: string, position: string}|null « Nos engagements », ou rien si le bloc est vide ou masqué sur ce devis.
     */
    private function engagements(Devis $devis): ?array
    {
        if ($devis->engagements_visible === false || $this->bloc('engagements') === '') {
            return null;
        }

        return [
            'texte' => TexteEnrichi::html($this->bloc('engagements')),
            'position' => ($this->blocs['engagements']['position'] ?? 'fin') === 'debut' ? 'debut' : 'fin',
        ];
    }

    /**
     * Mentions légales du pied de page : « Dupont Rénovation · SARL au capital de 10 000,00 € · SIRET ... ».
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
