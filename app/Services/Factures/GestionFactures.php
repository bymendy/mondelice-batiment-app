<?php

namespace App\Services\Factures;

use App\Enums\TypeAdresse;
use App\Models\Chantier;
use App\Models\Devis;
use App\Models\Facture;
use App\Models\SituationTravaux;
use App\Models\User;
use App\Services\Entreprise\ProfilEntreprise;
use App\Services\Planning\GestionPlanning;
use App\Services\Situations\GestionSituations;
use App\Services\Situations\LignesMarche;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Les factures (tâche 3.14, lot A, règles du 21 décembre 2026).
 *
 *  - Une facture appartient à un chantier qui a un devis accepté.
 *  - Facture d'acompte : le pourcentage d'acompte du devis ; une seule par
 *    devis, et avant toute facture de situation.
 *  - Facture de situation : une situation validée, facturée une seule fois ;
 *    les travaux de la période, moins l'acompte au prorata.
 *  - Un brouillon se recalcule, se modifie et se supprime. Valider donne le
 *    numéro, la date et l'échéance, et fige la facture.
 *  - Une facture émise ne se modifie pas : un avoir l'annule en entier.
 */
class GestionFactures
{
    public function __construct(private readonly NumerotationFactures $numerotation)
    {
    }

    /**
     * Prépare la facture d'acompte d'un chantier, en brouillon.
     *
     * @param Chantier $chantier
     * @param array{notes?: string|null} $donnees
     * @param User $auteur
     * @return Facture
     *
     * @throws ValidationException
     */
    public function creerAcompte(Chantier $chantier, array $donnees, User $auteur): Facture
    {
        $devis = $this->devisDuChantier($chantier);

        return DB::transaction(function () use ($chantier, $devis, $donnees, $auteur): Facture {
            Chantier::query()->whereKey($chantier->getKey())->lockForUpdate()->first();
            if ($this->vivantes($devis)->where('type', Facture::ACOMPTE)->exists()) {
                throw ValidationException::withMessages(['type' => 'Ce devis a déjà sa facture d\'acompte.']);
            }
            if ($this->vivantes($devis)->where('type', Facture::SITUATION)->exists()) {
                throw ValidationException::withMessages(['type' => 'Une facture de situation existe déjà pour ce chantier : l\'acompte se facture avant.']);
            }
            if (self::pourcentageAcompte($devis) <= 0) {
                throw ValidationException::withMessages(['type' => 'Ce devis ne prévoit pas d\'acompte.']);
            }

            $facture = $this->nouvelle($chantier, $devis, Facture::ACOMPTE, null, $donnees, $auteur);
            $this->recalculer($facture, $chantier);
            if (GestionSituations::cts($facture->total_ttc) <= 0) {
                throw ValidationException::withMessages(['type' => 'Le montant de l\'acompte est nul : il n\'y a rien à facturer.']);
            }
            $this->journal($facture, 'facture_creee', $auteur, [], 'Facture d\'acompte préparée.');

            return $facture;
        });
    }

    /**
     * Prépare la facture d'une situation validée, en brouillon.
     *
     * @param Chantier $chantier
     * @param int $situation
     * @param array{notes?: string|null} $donnees
     * @param User $auteur
     * @return Facture
     *
     * @throws ValidationException
     */
    public function creerSituation(Chantier $chantier, int $situation, array $donnees, User $auteur): Facture
    {
        $devis = $this->devisDuChantier($chantier);

        return DB::transaction(function () use ($chantier, $devis, $situation, $donnees, $auteur): Facture {
            Chantier::query()->whereKey($chantier->getKey())->lockForUpdate()->first();
            $trouvee = SituationTravaux::query()->where('chantier_id', $chantier->getKey())->find($situation);
            if ($trouvee === null) {
                throw ValidationException::withMessages(['situation_id' => 'Cette situation n\'est pas une situation de ce chantier.']);
            }
            if ((string) $trouvee->statut !== SituationTravaux::VALIDEE) {
                throw ValidationException::withMessages(['situation_id' => 'Seule une situation validée se facture.']);
            }
            if (Facture::query()->where('situation_id', $trouvee->getKey())->where('type', Facture::SITUATION)->where('statut', '<>', Facture::ANNULEE)->exists()) {
                throw ValidationException::withMessages(['situation_id' => sprintf('La situation n° %d a déjà sa facture.', (int) $trouvee->numero)]);
            }
            if ($this->vivantes($devis)->where('type', Facture::ACOMPTE)->where('statut', Facture::BROUILLON)->exists()) {
                throw ValidationException::withMessages(['situation_id' => 'La facture d\'acompte est encore en brouillon. Validez-la ou supprimez-la d\'abord : la facture de situation en déduit une part.']);
            }

            $facture = $this->nouvelle($chantier, $devis, Facture::SITUATION, (int) $trouvee->getKey(), $donnees, $auteur);
            $this->recalculer($facture, $chantier);
            $this->journal($facture, 'facture_creee', $auteur, [], sprintf('Facture de la situation n° %d préparée.', (int) $trouvee->numero));

            return $facture;
        });
    }

    /**
     * Modifie un brouillon : ses notes. Ses montants sont refaits.
     *
     * @param Facture $facture
     * @param array{notes?: string|null} $donnees
     * @param User $auteur
     * @return Facture
     *
     * @throws ValidationException
     */
    public function modifier(Facture $facture, array $donnees, User $auteur): Facture
    {
        $this->exigerBrouillon($facture, 'se modifie');

        return DB::transaction(function () use ($facture, $donnees, $auteur): Facture {
            if (array_key_exists('notes', $donnees)) {
                $notes = trim((string) $donnees['notes']);
                $facture->notes = $notes === '' ? null : $notes;
            }
            $this->recalculer($facture, $facture->chantier);
            $this->journal($facture, 'facture_modifiee', $auteur, [], 'Facture en brouillon modifiée.');

            return $facture;
        });
    }

    /**
     * Supprime un brouillon. Il n'avait pas de numéro : la suite reste continue.
     *
     * @param Facture $facture
     * @param User $auteur
     * @return void
     *
     * @throws ValidationException
     */
    public function supprimer(Facture $facture, User $auteur): void
    {
        $this->exigerBrouillon($facture, 'se supprime');

        DB::transaction(function () use ($facture, $auteur): void {
            $this->journal($facture, 'facture_supprimee', $auteur, [], 'Facture en brouillon supprimée.');
            $facture->delete();
        });
    }

    /**
     * Valide un brouillon : la facture reçoit son numéro, sa date et son
     * échéance ; le client et l'adresse du chantier sont copiés ; elle est figée.
     *
     * @param Facture $facture
     * @param array{date_facture?: string|null, echeance_le?: string|null} $donnees
     * @param User $auteur
     * @return Facture
     *
     * @throws ValidationException
     */
    public function valider(Facture $facture, array $donnees, User $auteur): Facture
    {
        $this->exigerBrouillon($facture, 'se valide');
        $chantier = $facture->chantier;

        return DB::transaction(function () use ($facture, $chantier, $donnees, $auteur): Facture {
            Chantier::query()->whereKey($chantier->getKey())->lockForUpdate()->first();
            $this->numerotation->verrouiller((string) $facture->tenant_id, (string) $facture->type);
            $this->recalculer($facture, $chantier);

            $date = $this->dateDEmission((string) $facture->type, $donnees['date_facture'] ?? null);
            $echeance = $this->echeance($facture, $date, $donnees['echeance_le'] ?? null);
            $numero = $this->numerotation->suivant((string) $facture->type, substr($date, 0, 4));

            $facture->forceFill([
                'statut' => Facture::EMISE,
                'numero' => $numero,
                'date_facture' => $date,
                'echeance_le' => $echeance,
                'client_fige' => $this->clientFige($facture),
                'adresse_chantier_figee' => $this->adresse($chantier->adresseChantier),
                'validee_le' => now(),
                'validee_par' => $auteur->getKey(),
            ])->save();
            $this->journal($facture, 'facture_validee', $auteur, [], sprintf('Facture %s émise.', $numero));

            return $facture;
        });
    }

    /**
     * Annule une facture émise par un avoir, en totalité. L'avoir est émis
     * tout de suite, avec son propre numéro.
     *
     * @param Facture $facture
     * @param string|null $motif Obligatoire.
     * @param User $auteur
     * @return Facture L'avoir.
     *
     * @throws ValidationException
     */
    public function avoir(Facture $facture, ?string $motif, User $auteur): Facture
    {
        if ((string) $facture->type === Facture::AVOIR) {
            throw ValidationException::withMessages(['facture' => 'Un avoir ne s\'annule pas.']);
        }
        if ((string) $facture->statut !== Facture::EMISE) {
            throw ValidationException::withMessages([
                'facture' => sprintf('Seule une facture « %s » s\'annule par un avoir. Celle-ci est « %s ».', Facture::STATUTS[Facture::EMISE], Facture::STATUTS[(string) $facture->statut] ?? $facture->statut),
            ]);
        }
        $motif = trim((string) $motif);
        if ($motif === '') {
            throw ValidationException::withMessages(['motif' => 'Un motif est obligatoire pour émettre un avoir.']);
        }
        // Lot B : une facture qui a des paiements ne s'annule pas par un avoir.
        if (GestionSituations::cts($facture->montant_regle) > 0) {
            throw ValidationException::withMessages(['facture' => 'Cette facture a des paiements. Annulez-les d\'abord : une facture réglée, même en partie, ne s\'annule pas par un avoir.']);
        }

        return DB::transaction(function () use ($facture, $motif, $auteur): Facture {
            Chantier::query()->whereKey($facture->chantier_id)->lockForUpdate()->first();
            // Les factures de situation ont déduit une part de l'acompte : il ne s'annule pas sous elles.
            if ((string) $facture->type === Facture::ACOMPTE
                && Facture::query()->where('devis_id', $facture->devis_id)->where('type', Facture::SITUATION)->where('statut', '<>', Facture::ANNULEE)->exists()) {
                throw ValidationException::withMessages(['facture' => 'Des factures de situation ont déduit une part de cet acompte. Annulez-les d\'abord.']);
            }
            $this->numerotation->verrouiller((string) $facture->tenant_id, Facture::AVOIR);
            $date = $this->dateDEmission(Facture::AVOIR, null);

            $avoir = new Facture();
            $avoir->forceFill([
                'chantier_id' => $facture->chantier_id,
                'devis_id' => $facture->devis_id,
                'client_id' => $facture->client_id,
                'facture_origine_id' => $facture->getKey(),
                'type' => Facture::AVOIR,
                'statut' => Facture::EMISE,
                'numero' => $this->numerotation->suivant(Facture::AVOIR, substr($date, 0, 4)),
                'date_facture' => $date,
                'acompte_pct' => $facture->acompte_pct,
                'retenue_pct' => $facture->retenue_pct,
                'retenue_base' => $facture->retenue_base,
                'detail_tva' => self::oppose($facture->detail_tva ?? []),
                'client_fige' => $facture->client_fige,
                'adresse_chantier_figee' => $facture->adresse_chantier_figee,
                'motif' => $motif,
                'cree_par' => $auteur->getKey(),
                'validee_le' => now(),
                'validee_par' => $auteur->getKey(),
            ]);
            foreach (['travaux_ht', 'travaux_tva', 'travaux_ttc', 'acompte_deduit_ht', 'acompte_deduit_tva', 'acompte_deduit_ttc', 'total_ht', 'total_tva', 'total_ttc', 'retenue_montant'] as $champ) {
                $avoir->{$champ} = -1 * GestionSituations::cts($facture->{$champ}) / 100;
            }
            $avoir->save();

            $facture->forceFill(['statut' => Facture::ANNULEE, 'annulee_le' => now(), 'annulee_par' => $auteur->getKey()])->save();
            $this->journal($avoir, 'avoir_emis', $auteur, ['motif' => $motif, 'facture_annulee' => $facture->numero], sprintf('Avoir %s émis : il annule la facture %s.', $avoir->numero, $facture->numero));
            $this->journal($facture, 'facture_annulee', $auteur, ['motif' => $motif, 'avoir' => $avoir->numero], sprintf('Facture %s annulée par l\'avoir %s.', $facture->numero, $avoir->numero));
            // Tâche 3.15, lot C : après un avoir, le statut du chantier suit ses paiements.
            $chantier = Chantier::query()->find($facture->chantier_id);
            if ($chantier !== null) {
                \App\Services\Chantiers\ClotureFinanciere::suivre($chantier, $auteur);
            }

            return $avoir;
        });
    }

    /**
     * Le détail par taux d'un avoir : celui de la facture, montants opposés.
     *
     * @param array<int, array<string, float|int>> $detail
     * @return array<int, array<string, float>>
     */
    private static function oppose(array $detail): array
    {
        $oppose = [];
        foreach ($detail as $parTaux) {
            $ligne = [];
            foreach ($parTaux as $cle => $valeur) {
                $ligne[$cle] = $cle === 'taux' ? (float) $valeur : -1 * GestionSituations::cts($valeur) / 100;
            }
            $oppose[] = $ligne;
        }

        return $oppose;
    }

    /**
     * Le pourcentage d'acompte d'un devis : le sien, à défaut celui de l'entreprise.
     *
     * @param Devis $devis
     * @return float Zéro : pas d'acompte.
     */
    public static function pourcentageAcompte(Devis $devis): float
    {
        return (float) ($devis->acompte_pct ?? ProfilEntreprise::conditions()->acompte_pct ?? 0);
    }

    /**
     * La facture d'acompte émise d'un devis, s'il y en a une.
     *
     * @param int $devis
     * @return Facture|null
     */
    public static function acompteEmis(int $devis): ?Facture
    {
        return Facture::query()->where('devis_id', $devis)->where('type', Facture::ACOMPTE)->whereIn('statut', [Facture::EMISE, Facture::PAYEE])->first();
    }

    /**
     * Refait les montants d'un brouillon.
     *
     * @param Facture $facture
     * @param Chantier $chantier
     * @return void
     *
     * @throws ValidationException
     */
    private function recalculer(Facture $facture, Chantier $chantier): void
    {
        $lignes = []; // Par taux : travaux HT, TVA des travaux, acompte déduit HT, TVA de l'acompte déduit.
        // Lot C : la retenue de garantie ne porte que sur une facture de situation.
        $retenue = ['pct' => null, 'base' => null, 'montant' => 0];
        if ((string) $facture->type === Facture::ACOMPTE) {
            $pct100 = GestionSituations::pct100(self::pourcentageAcompte($this->devisDuChantier($chantier)));
            $facture->acompte_pct = $pct100 / 100;
            foreach (CalculFacture::acompte($chantier, $pct100) as $taux100 => $t) {
                // L'acompte n'est pas un travail fait : il entre directement dans le total.
                $lignes[$taux100] = [0, 0, -1 * $t['ht'], -1 * $t['tva']];
            }
        } else {
            $situation = SituationTravaux::query()->find($facture->situation_id);
            if ($situation === null || (string) $situation->statut !== SituationTravaux::VALIDEE) {
                throw ValidationException::withMessages(['facture' => 'La situation de cette facture n\'est plus validée. Supprimez ce brouillon.']);
            }
            $acompte = self::acompteEmis((int) $facture->devis_id);
            $facture->acompte_pct = $acompte?->acompte_pct;
            foreach (CalculFacture::situation($situation, (int) $facture->devis_id, $acompte) as $taux100 => $t) {
                $lignes[$taux100] = [$t['travaux_ht'], $t['travaux_tva'], $t['deduit_ht'], $t['deduit_tva']];
            }
            $retenue = $this->retenue($chantier, $situation);
        }

        $somme = fn (int $rang): int => array_sum(array_map(fn (array $l): int => $l[$rang], $lignes));
        $estAcompte = (string) $facture->type === Facture::ACOMPTE;
        // Sur une facture d'acompte, rien n'est déduit : les colonnes « acompte déduit » restent à zéro.
        $deduitHt = $estAcompte ? 0 : $somme(2);
        $deduitTva = $estAcompte ? 0 : $somme(3);
        $totalHt = $somme(0) - $somme(2);
        $totalTva = $somme(1) - $somme(3);

        $facture->forceFill([
            'travaux_ht' => $somme(0) / 100,
            'travaux_tva' => $somme(1) / 100,
            'travaux_ttc' => ($somme(0) + $somme(1)) / 100,
            'acompte_deduit_ht' => $deduitHt / 100,
            'acompte_deduit_tva' => $deduitTva / 100,
            'acompte_deduit_ttc' => ($deduitHt + $deduitTva) / 100,
            'total_ht' => $totalHt / 100,
            'total_tva' => $totalTva / 100,
            'total_ttc' => ($totalHt + $totalTva) / 100,
            // Lot C : le total ne change pas ; la retenue réduit seulement ce qui est payable tout de suite.
            'retenue_pct' => $retenue['pct'],
            'retenue_base' => $retenue['base'],
            'retenue_montant' => $retenue['montant'] / 100,
            'detail_tva' => array_map(
                fn (int $taux100, array $l): array => [
                    'taux' => $taux100 / 100,
                    'travaux_ht' => $l[0] / 100,
                    'travaux_tva' => $l[1] / 100,
                    'acompte_deduit_ht' => ($estAcompte ? 0 : $l[2]) / 100,
                    'acompte_deduit_tva' => ($estAcompte ? 0 : $l[3]) / 100,
                    'base_ht' => ($l[0] - $l[2]) / 100,
                    'tva' => ($l[1] - $l[3]) / 100,
                ],
                array_keys($lignes),
                array_values($lignes)
            ),
        ])->save();
    }

    /**
     * @param Chantier $chantier
     * @param Devis $devis
     * @param string $type
     * @param int|null $situation
     * @param array{notes?: string|null} $donnees
     * @param User $auteur
     * @return Facture
     */
    private function nouvelle(Chantier $chantier, Devis $devis, string $type, ?int $situation, array $donnees, User $auteur): Facture
    {
        $notes = trim((string) ($donnees['notes'] ?? ''));
        $facture = new Facture();
        $facture->forceFill([
            'chantier_id' => $chantier->getKey(),
            'devis_id' => $devis->getKey(),
            'client_id' => $chantier->client_id,
            'situation_id' => $situation,
            'type' => $type,
            'statut' => Facture::BROUILLON,
            'notes' => $notes === '' ? null : $notes,
            'cree_par' => $auteur->getKey(),
        ])->save();

        return $facture;
    }

    /**
     * @param Chantier $chantier
     * @return Devis Le devis accepté du chantier.
     *
     * @throws ValidationException
     */
    private function devisDuChantier(Chantier $chantier): Devis
    {
        if ((string) $chantier->statut === 'annule') {
            throw ValidationException::withMessages(['chantier' => 'Ce chantier est annulé : il ne se facture plus.']);
        }
        $devis = LignesMarche::devisAccepte($chantier);
        if ($devis === null) {
            throw ValidationException::withMessages(['chantier' => 'Ce chantier n\'a pas de devis accepté : il n\'y a rien à facturer. Faites un devis, marquez-le accepté : il se rattachera au chantier.']);
        }

        return $devis;
    }

    /**
     * @param Devis $devis
     * @return \Illuminate\Database\Eloquent\Builder<Facture> Les factures du devis qui ne sont pas annulées.
     */
    private function vivantes(Devis $devis)
    {
        return Facture::query()->where('devis_id', $devis->getKey())->where('statut', '<>', Facture::ANNULEE);
    }

    /**
     * La date d'émission : pas dans le futur, et jamais avant la dernière
     * pièce de la même suite. Les dates suivent ainsi les numéros.
     *
     * @param string $type
     * @param string|null $valeur Aujourd'hui, si elle n'est pas donnée.
     * @return string
     *
     * @throws ValidationException
     */
    private function dateDEmission(string $type, ?string $valeur): string
    {
        $aujourdhui = Carbon::now(GestionPlanning::FUSEAU)->toDateString();
        $date = $valeur === null || $valeur === '' ? $aujourdhui : Carbon::parse($valeur, GestionPlanning::FUSEAU)->toDateString();
        if ($date > $aujourdhui) {
            throw ValidationException::withMessages(['date_facture' => 'La date d\'une facture n\'est pas dans le futur.']);
        }
        $suite = Facture::query()->whereNotNull('numero');
        $suite = $type === Facture::AVOIR ? $suite->where('type', Facture::AVOIR) : $suite->where('type', '<>', Facture::AVOIR);
        $derniere = $suite->max('date_facture');
        if ($derniere !== null && $date < Carbon::parse($derniere)->toDateString()) {
            throw ValidationException::withMessages(['date_facture' => sprintf('La date ne vient pas avant celle de la dernière facture émise (%s) : les dates suivent les numéros.', Carbon::parse($derniere)->format('d/m/Y'))]);
        }

        return $date;
    }

    /**
     * L'échéance : celle qui est donnée, sinon les conditions de règlement de
     * l'entreprise. Une facture d'acompte est payable à réception.
     *
     * @param Facture $facture
     * @param string $date La date d'émission.
     * @param string|null $valeur
     * @return string
     *
     * @throws ValidationException
     */
    private function echeance(Facture $facture, string $date, ?string $valeur): string
    {
        if ($valeur !== null && $valeur !== '') {
            $echeance = Carbon::parse($valeur, GestionPlanning::FUSEAU)->toDateString();
            if ($echeance < $date) {
                throw ValidationException::withMessages(['echeance_le' => 'L\'échéance ne vient pas avant la date de la facture.']);
            }

            return $echeance;
        }
        $conditions = ProfilEntreprise::conditions();
        if ((string) $facture->type === Facture::ACOMPTE || $conditions->delai_jours === null) {
            return $date;
        }
        $echeance = Carbon::parse($date, GestionPlanning::FUSEAU)->addDays((int) $conditions->delai_jours);

        // « 30 jours fin de mois » : trente jours, puis la fin du mois atteint.
        return ($conditions->type_delai === 'fin_de_mois' ? $echeance->endOfMonth() : $echeance)->toDateString();
    }

    /**
     * Le client, tel qu'il est au moment de la validation.
     *
     * @param Facture $facture
     * @return array<string, mixed>
     */
    private function clientFige(Facture $facture): array
    {
        $client = $facture->client;
        $siret = preg_replace('/\D/', '', (string) $client?->siret);

        return [
            'nom' => $client?->nomAffiche(),
            'type' => $client?->type?->value,
            'siret' => $siret === '' ? null : $siret,
            // Le SIREN : les neuf premiers chiffres du SIRET.
            'siren' => strlen((string) $siret) >= 9 ? substr((string) $siret, 0, 9) : null,
            'tva_intra' => $client?->tva_intra,
            'adresse_facturation' => $this->adresse($client?->adresses()->where('type', TypeAdresse::Facturation->value)->first()),
        ];
    }

    /**
     * @param \App\Models\Adresse|null $adresse
     * @return array<string, string|null>|null
     */
    private function adresse($adresse): ?array
    {
        return $adresse === null ? null : [
            'ligne1' => $adresse->ligne1,
            'ligne2' => $adresse->ligne2,
            'code_postal' => $adresse->code_postal,
            'ville' => $adresse->ville,
            'pays' => $adresse->pays,
        ];
    }

    /**
     * @param Facture $facture
     * @param string $action
     * @return void
     *
     * @throws ValidationException
     */
    private function exigerBrouillon(Facture $facture, string $action): void
    {
        if ((string) $facture->statut !== Facture::BROUILLON) {
            throw ValidationException::withMessages([
                'facture' => sprintf('Seule une facture en brouillon %s. Celle-ci est « %s » : elle se corrige par un avoir.', $action, Facture::STATUTS[(string) $facture->statut] ?? $facture->statut),
            ]);
        }
    }

    /**
     * @param Facture $facture
     * @param string $evenement
     * @param User $auteur
     * @param array<string, mixed> $plus
     * @param string $phrase
     * @return void
     */
    private function journal(Facture $facture, string $evenement, User $auteur, array $plus, string $phrase): void
    {
        activity()
            ->performedOn($facture)
            ->causedBy($auteur)
            ->event($evenement)
            ->withProperties([
                'chantier_id' => (int) $facture->chantier_id,
                'type' => (string) $facture->type,
                'numero' => $facture->numero,
                'statut' => (string) $facture->statut,
                'total_ht' => (float) $facture->total_ht,
                'total_ttc' => (float) $facture->total_ttc,
            ] + $plus)
            ->log($phrase);
    }

    /**
     * La retenue de garantie d'une facture de situation (lot C) : le taux du
     * devis d'origine, la base de calcul de l'entreprise. Rien n'est retenu
     * si le devis ne prévoit pas de retenue, ni si le chantier a une caution.
     *
     * @param Chantier $chantier
     * @param SituationTravaux $situation
     * @return array{pct: float|null, base: string|null, montant: int} Le montant est en centimes.
     */
    private function retenue(Chantier $chantier, SituationTravaux $situation): array
    {
        $devis = LignesMarche::devisAccepte($chantier);
        $pct100 = GestionSituations::pct100($devis?->retenue_garantie_pct ?? 0);
        if ($pct100 <= 0) {
            return ['pct' => null, 'base' => null, 'montant' => 0];
        }
        $base = ProfilEntreprise::conditions()->retenue_garantie_base === 'ht' ? 'ht' : 'ttc';
        // Une caution bancaire remplace la retenue : le taux reste noté, rien n'est retenu.
        // Tâche 3.15, lot A : une retenue déjà libérée ne retient plus rien non plus.
        $caution = (string) $chantier->retenue_forme === 'caution' || LiberationRetenue::date($chantier, $devis?->type_marche) !== null;

        return ['pct' => $pct100 / 100, 'base' => $base, 'montant' => $caution ? 0 : CalculFacture::retenue($situation, $pct100, $base)];
    }
}
