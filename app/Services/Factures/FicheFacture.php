<?php

namespace App\Services\Factures;

use App\Models\Chantier;
use App\Models\Facture;
use App\Models\SituationTravaux;
use App\Models\User;
use App\Services\Planning\FichePlanning;
use App\Services\Planning\GestionPlanning;
use App\Services\Situations\LignesMarche;
use Illuminate\Support\Carbon;

/**
 * Ce que l'API dit des factures (tâche 3.14, lot A).
 *
 * Une facture ne donne jamais ni prix de revient, ni marge.
 */
final class FicheFacture
{
    public const RELATIONS = ['chantier', 'devis', 'client', 'situation', 'factureOrigine', 'avoir', 'createur:id,name', 'valideePar:id,name', 'annuleePar:id,name',
        'paiements.saisiPar:id,name', 'paiements.annulePar:id,name', 'litigePar:id,name', 'documentOriginal'];

    /**
     * @param Facture $facture Avec les relations de `RELATIONS`.
     * @param User $lecteur
     * @return array<string, mixed>
     */
    public static function pour(Facture $facture, User $lecteur): array
    {
        $statut = (string) $facture->statut;
        $type = (string) $facture->type;
        $chantier = $facture->chantier;
        $lien = fn (?Facture $autre): ?array => $autre === null ? null : ['id' => $autre->getKey(), 'numero' => $autre->numero, 'statut' => (string) $autre->statut];

        return [
            'id' => $facture->getKey(),
            'numero' => $facture->numero,
            'type' => $type,
            'type_libelle' => Facture::TYPES[$type] ?? $type,
            'statut' => $statut,
            'statut_libelle' => Facture::STATUTS[$statut] ?? $statut,
            // Calculé, jamais enregistré : une facture émise dont l'échéance est passée.
            'en_retard' => self::enRetard($facture),
            // Lot B : le règlement. Le reste dû et l'état se calculent ; ils ne valent que pour une facture émise ou payée.
            'montant_regle' => (float) $facture->montant_regle,
            'reste_du' => self::resteDu($facture),
            // Lot C : la retenue de garantie. Le net à payer est le total moins la retenue ; le reste exigible ne compte pas la retenue.
            'retenue' => $facture->retenue_pct === null ? null : ['pourcentage' => (float) $facture->retenue_pct, 'base' => $facture->retenue_base, 'montant' => (float) $facture->retenue_montant,
                // Tâche 3.15, lot A : le jour où cette retenue est devenue exigible.
                'liberee_le' => LiberationRetenue::pourFacture($facture)],
            'net_a_payer' => round((float) $facture->total_ttc - (float) $facture->retenue_montant, 2),
            'reste_exigible' => self::etatReglement($facture) === null ? null : GestionReglements::resteExigible($facture) / 100,
            'etat_reglement' => self::etatReglement($facture),
            'payee_le' => $facture->payee_le?->toDateString(),
            // Lot D2 : l'original figé (rien tant que la facture n'a pas été imprimée ni rattrapée).
            'original' => \App\Services\Pdf\ArchiveFacture::resume($facture->documentOriginal),
            'litige' => ! $facture->litige ? null : ['motif' => $facture->litige_motif, 'depuis' => FichePlanning::heure($facture->litige_le), 'par' => $facture->litigePar?->name],
            'rappel' => RappelsReglement::pour($facture),
            'paiements' => self::paiements($facture, $lecteur),
            'chantier' => $chantier === null ? null : ['id' => $chantier->getKey(), 'numero' => $chantier->numero, 'titre' => $chantier->titre],
            'devis' => $facture->devis === null ? null : ['id' => $facture->devis->getKey(), 'numero' => $facture->devis->numero],
            'client' => $facture->client === null ? null : ['id' => $facture->client->getKey(), 'nom' => $facture->client->nomAffiche()],
            'situation' => $facture->situation === null ? null : ['id' => $facture->situation->getKey(), 'numero' => $facture->situation->numero, 'avancement_pct' => (float) $facture->situation->avancement_pct],
            // Pour un avoir : la facture annulée. Pour une facture annulée : son avoir.
            'facture_origine' => $lien($facture->factureOrigine),
            'avoir' => $lien($facture->avoir),
            'date_facture' => $facture->date_facture?->toDateString(),
            'echeance_le' => $facture->echeance_le?->toDateString(),
            'acompte_pct' => $facture->acompte_pct === null ? null : (float) $facture->acompte_pct,
            // Les travaux de la période, l'acompte déduit, et le total de la facture.
            'travaux_ht' => (float) $facture->travaux_ht,
            'travaux_tva' => (float) $facture->travaux_tva,
            'travaux_ttc' => (float) $facture->travaux_ttc,
            'acompte_deduit_ht' => (float) $facture->acompte_deduit_ht,
            'acompte_deduit_tva' => (float) $facture->acompte_deduit_tva,
            'acompte_deduit_ttc' => (float) $facture->acompte_deduit_ttc,
            'total_ht' => (float) $facture->total_ht,
            'total_tva' => (float) $facture->total_tva,
            'total_ttc' => (float) $facture->total_ttc,
            'tva' => $facture->detail_tva ?? [],
            // Copies figées à la validation.
            'client_fige' => $facture->client_fige,
            'adresse_chantier_figee' => $facture->adresse_chantier_figee,
            'motif' => $facture->motif,
            'notes' => $facture->notes,
            'cree_par' => $facture->createur?->name,
            'validee_le' => FichePlanning::heure($facture->validee_le),
            'validee_par' => $facture->valideePar?->name,
            'annulee_le' => FichePlanning::heure($facture->annulee_le),
            'annulee_par' => $facture->annuleePar?->name,
            'actions_possibles' => self::actions($facture, $lecteur),
        ];
    }

    /**
     * Ce que la fiche d'un chantier dit de ses factures.
     *
     * @param Chantier $chantier
     * @param User $lecteur
     * @return array<string, mixed>|null null : le lecteur ne voit pas les factures.
     */
    public static function duChantier(Chantier $chantier, User $lecteur): ?array
    {
        if (! $lecteur->can('factures.voir')) {
            return null;
        }
        $duChantier = Facture::query()->where('chantier_id', $chantier->getKey());
        $emises = (clone $duChantier)->where('type', '<>', Facture::AVOIR)->whereIn('statut', [Facture::EMISE, Facture::PAYEE]);
        $devis = LignesMarche::devisAccepte($chantier);
        $acompte = $devis === null ? null : (clone $duChantier)->where('type', Facture::ACOMPTE)->where('statut', '<>', Facture::ANNULEE)->first();
        $facturees = (clone $duChantier)->where('type', Facture::SITUATION)->where('statut', '<>', Facture::ANNULEE)->pluck('situation_id')->all();

        return [
            'emises' => (int) (clone $emises)->count(),
            'brouillons' => (int) (clone $duChantier)->where('statut', Facture::BROUILLON)->count(),
            // Le total des factures émises, hors factures annulées et hors avoirs.
            'facture_ht' => round((float) (clone $emises)->sum('total_ht'), 2),
            'facture_ttc' => round((float) (clone $emises)->sum('total_ttc'), 2),
            // Lot B : ce qui est encaissé sur ces factures, et ce qui reste à encaisser.
            'encaisse_ttc' => round((float) (clone $emises)->sum('montant_regle'), 2),
            'reste_a_encaisser_ttc' => round((float) (clone $emises)->sum('total_ttc') - (float) (clone $emises)->sum('montant_regle'), 2),
            // Tâche 3.15, lot C : la jauge du paiement (part du marché facturée, part payée) et ce qui manque pour solder le chantier.
            'paiement' => self::paiement($chantier),
            // Lot C : la retenue de garantie du chantier.
            'retenue' => $devis === null ? null : self::retenueDuChantier($chantier, $devis, (clone $emises)->get(['total_ttc', 'montant_regle', 'retenue_montant'])),
            'acompte' => $devis === null ? null : [
                'pourcentage' => GestionFactures::pourcentageAcompte($devis),
                'facture' => $acompte === null ? null : ['id' => $acompte->getKey(), 'numero' => $acompte->numero, 'statut' => (string) $acompte->statut],
            ],
            // Les situations validées qui n'ont pas encore leur facture.
            'situations_a_facturer' => SituationTravaux::query()
                ->where('chantier_id', $chantier->getKey())
                ->where('statut', SituationTravaux::VALIDEE)
                ->whereNotIn('id', $facturees)
                ->orderBy('numero')
                ->get()
                ->map(fn (SituationTravaux $s): array => ['id' => $s->getKey(), 'numero' => $s->numero, 'periode_ttc' => (float) $s->periode_ttc])
                ->all(),
        ];
    }

    /**
     * La facture d'une situation, pour la fiche de la situation.
     *
     * @param SituationTravaux $situation
     * @param User $lecteur
     * @return array<string, mixed>|null Rien : pas de facture, ou le lecteur ne voit pas les factures.
     */
    public static function deLaSituation(SituationTravaux $situation, User $lecteur): ?array
    {
        if (! $lecteur->can('factures.voir')) {
            return null;
        }
        $facture = Facture::query()->where('situation_id', $situation->getKey())->where('type', Facture::SITUATION)->where('statut', '<>', Facture::ANNULEE)->first();

        return $facture === null ? null : ['id' => $facture->getKey(), 'numero' => $facture->numero, 'statut' => (string) $facture->statut];
    }

    /**
     * @param Facture $facture
     * @return bool
     */
    public static function enRetard(Facture $facture): bool
    {
        if ((string) $facture->statut !== Facture::EMISE || (string) $facture->type === Facture::AVOIR || $facture->echeance_le === null) {
            return false;
        }
        $aujourdhui = Carbon::now(GestionPlanning::FUSEAU)->toDateString();
        $echeance = $facture->echeance_le->toDateString();
        $reste = GestionReglements::resteDu($facture);
        $retenue = max(0, (int) round(((float) $facture->retenue_montant) * 100));
        $liberee = LiberationRetenue::pourFacture($facture);

        // Lot C : une facture dont il ne reste que la retenue de garantie n'est pas en retard.
        if ($liberee === null) {
            return $reste - $retenue > 0 && $echeance < $aujourdhui;
        }
        // Tâche 3.15, lot A : la retenue est libérée. Sa part a pour échéance le jour de la libération.
        if ($reste > $retenue) {
            return $echeance < $aujourdhui;
        }

        return $reste > 0 && max($echeance, $liberee) < $aujourdhui;
    }

    /**
     * @param Facture $facture
     * @param User $lecteur
     * @return list<string> Ce que le lecteur peut faire maintenant.
     */
    private static function actions(Facture $facture, User $lecteur): array
    {
        $statut = (string) $facture->statut;
        if ($statut === Facture::BROUILLON) {
            return array_values(array_filter([
                $lecteur->can('factures.modifier') ? 'modifier' : null,
                $lecteur->can('factures.valider') ? 'valider' : null,
                $lecteur->can('factures.supprimer') ? 'supprimer' : null,
            ]));
        }

        if ($statut !== Facture::EMISE || (string) $facture->type === Facture::AVOIR) {
            return [];
        }
        $ecrit = $lecteur->can('factures.modifier');
        $regle = (float) $facture->montant_regle > 0;

        return array_values(array_filter([
            // Une facture qui a des paiements ne s'annule pas par un avoir.
            $lecteur->can('factures.valider') && ! $regle ? 'avoir' : null,
            $ecrit && (float) self::resteDu($facture) > 0 ? 'paiement' : null,
            $ecrit ? ($facture->litige ? 'lever_litige' : 'litige') : null,
        ]));
    }

    /**
     * Ce qui reste à régler, pour une facture émise ou payée.
     *
     * @param Facture $facture
     * @return float|null Rien pour un brouillon, une facture annulée ou un avoir.
     */
    public static function resteDu(Facture $facture): ?float
    {
        return self::etatReglement($facture) === null ? null : GestionReglements::resteDu($facture) / 100;
    }

    /**
     * L'état du règlement, calculé : non_regle, partiel ou regle.
     *
     * @param Facture $facture
     * @return string|null Rien pour un brouillon, une facture annulée ou un avoir.
     */
    public static function etatReglement(Facture $facture): ?string
    {
        if ((string) $facture->type === Facture::AVOIR || ! in_array((string) $facture->statut, [Facture::EMISE, Facture::PAYEE], true)) {
            return null;
        }
        if ((string) $facture->statut === Facture::PAYEE) {
            return 'regle';
        }

        // Lot C : le net est réglé, seule la retenue de garantie reste due.
        if (GestionReglements::resteExigible($facture) <= 0 && (float) $facture->retenue_montant > 0) {
            return 'retenue_en_attente';
        }

        return (float) $facture->montant_regle > 0 ? 'partiel' : 'non_regle';
    }

    /**
     * Les paiements de la facture. Un paiement annulé reste visible.
     *
     * @param Facture $facture
     * @param User $lecteur
     * @return list<array<string, mixed>>
     */
    private static function paiements(Facture $facture, User $lecteur): array
    {
        $ecrit = $lecteur->can('factures.modifier');

        return $facture->paiements->map(fn (\App\Models\Paiement $paiement): array => [
            'id' => $paiement->getKey(),
            'date_paiement' => $paiement->date_paiement->toDateString(),
            'montant' => (float) $paiement->montant,
            'mode' => (string) $paiement->mode,
            'mode_libelle' => \App\Models\Paiement::MODES[(string) $paiement->mode] ?? (string) $paiement->mode,
            'reference' => $paiement->reference,
            'notes' => $paiement->notes,
            'statut' => (string) $paiement->statut,
            'saisi_par' => $paiement->saisiPar?->name,
            'annule_le' => FichePlanning::heure($paiement->annule_le),
            'annule_par' => $paiement->annulePar?->name,
            'annule_motif' => $paiement->annule_motif,
            'annulable' => $ecrit && (string) $paiement->statut === \App\Models\Paiement::ACTIF,
        ])->values()->all();
    }

    /**
     * La retenue de garantie d'un chantier (lot C) : ce que prévoit le devis,
     * la forme choisie, ce qui a été retenu et ce qui reste retenu.
     *
     * @param Chantier $chantier
     * @param \App\Models\Devis $devis Le devis accepté du chantier.
     * @param \Illuminate\Support\Collection<int, Facture> $emises Les factures émises ou payées, hors avoirs.
     * @return array<string, mixed>
     */
    private static function retenueDuChantier(Chantier $chantier, \App\Models\Devis $devis, $emises): array
    {
        $cts = fn (mixed $montant): int => (int) round(((float) $montant) * 100);
        $retenu = (int) $emises->sum(fn (Facture $f): int => $cts($f->retenue_montant));
        // Ce qui reste retenu : la part de la retenue qui n'est pas encore réglée.
        $reste = (int) $emises->sum(fn (Facture $f): int => max(0, min($cts($f->retenue_montant), $cts($f->total_ttc) - $cts($f->montant_regle))));

        return [
            'pourcentage' => (float) $devis->retenue_garantie_pct,
            'type_marche' => (string) ($devis->type_marche ?? 'prive'),
            'forme' => (string) ($chantier->retenue_forme ?? 'retenue'),
            'caution_reference' => $chantier->caution_reference,
            'retenu' => $retenu / 100,
            'reste_retenu' => $reste / 100,
        ] + self::liberation($chantier, $devis);
    }

    /**
     * Où en est la libération de la retenue du chantier (tâche 3.15, lot A).
     *
     * @param Chantier $chantier
     * @param \App\Models\Devis $devis Le devis accepté du chantier.
     * @return array<string, mixed>
     */
    private static function liberation(Chantier $chantier, \App\Models\Devis $devis): array
    {
        $etat = LiberationRetenue::etat($chantier, $devis->type_marche);
        $prevue = (float) $devis->retenue_garantie_pct > 0;
        $actions = [];
        if ($prevue && ! $etat['liberee']) {
            $actions = ['liberer', $chantier->retenue_opposition ? 'lever_opposition' : 'opposition'];
        } elseif ($prevue && $etat['origine'] === LiberationRetenue::ECHEANCE) {
            // Une opposition reçue à temps, mais notée en retard.
            $actions = ['opposition'];
        } elseif ($prevue && $etat['origine'] === LiberationRetenue::MANUELLE) {
            $echeance = $etat['echeance_le'];
            $actions = $echeance !== null && $echeance <= Carbon::now(GestionPlanning::FUSEAU)->toDateString() ? [] : ['annuler_liberation'];
        }

        return [
            // L'échéance légale : un an après la réception. Rien sans réception, ni pour un marché public.
            'echeance_le' => $etat['echeance_le'],
            'liberee' => $etat['liberee'],
            'liberee_le' => $etat['liberee_le'],
            // echeance, manuelle ou caution.
            'liberation_origine' => $etat['origine'],
            'liberation_prevue_le' => $etat['prevue_le'],
            'opposition' => ! $chantier->retenue_opposition ? null : ['motif' => $chantier->retenue_opposition_motif, 'depuis' => FichePlanning::heure($chantier->retenue_opposition_le)],
            'actions_possibles' => $actions,
        ];
    }

    /**
     * La jauge du paiement d'un chantier (tâche 3.15, lot C) : la part du
     * marché déjà facturée, la part déjà payée, et ce qui manque pour que
     * le chantier soit soldé.
     *
     * @param Chantier $chantier
     * @return array<string, mixed>
     */
    private static function paiement(Chantier $chantier): array
    {
        $etat = \App\Services\Chantiers\ClotureFinanciere::etat($chantier);

        return [
            'marche_ttc' => $etat['marche_ttc'],
            'facture_ttc' => $etat['facture_ttc'],
            'encaisse_ttc' => $etat['encaisse_ttc'],
            // De 0 à 100, par rapport au marché TTC (devis accepté et avenants acceptés). Rien sans marché.
            'pourcentage_facture' => $etat['pourcentage_facture'],
            'pourcentage_paye' => $etat['pourcentage_paye'],
            'tout_paye' => $etat['tout_paye'],
            'reste_a_faire' => array_map(
                fn (string $raison): array => ['code' => $raison, 'message' => \App\Services\Chantiers\ClotureFinanciere::RAISONS[$raison]],
                $etat['raisons']
            ),
        ];
    }
}
