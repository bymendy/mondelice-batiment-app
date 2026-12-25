<?php

namespace App\Services\Chantiers;

use App\Models\Chantier;
use App\Models\ChantierStatut;
use App\Models\Facture;
use App\Models\SituationTravaux;
use App\Models\User;
use App\Services\Devis\MarcheDevis;
use App\Services\Situations\GestionSituations;
use App\Services\Situations\LignesMarche;
use App\Support\OrigineAction;
use Illuminate\Support\Facades\DB;

/**
 * La clôture financière d'un chantier (tâche 3.15, lot C, règles du 25 décembre 2026).
 *
 * « Soldé » veut dire : tout est payé, retenue de garantie comprise. C'est le cas quand :
 *  - le chantier a un devis accepté, et aucun avenant n'attend de réponse ;
 *  - le marché est facturé en entier : la dernière situation validée est à
 *    100 %, et chaque situation validée a sa facture ;
 *  - aucune facture n'est en brouillon ;
 *  - toutes les factures sont « Payées ».
 *
 * Un chantier « Réceptionné » passe alors à « Soldé » tout seul : après un
 * paiement, après un avoir, ou à la réception d'un chantier déjà payé.
 * Un paiement annulé sur un chantier « Soldé » le ramène à « Réceptionné ».
 * Ce retour est réservé à l'application : il n'est pas dans la machine à
 * états, et personne ne peut le demander à la main.
 *
 * Le passage à la main vers « Soldé » reste permis. S'il reste quelque chose
 * à facturer ou à payer, il demande une confirmation et dit pourquoi.
 * Un chantier sans devis n'a pas de facture ici : il se solde à la main.
 *
 * Ce service travaille dans l'entreprise courante.
 */
final class ClotureFinanciere
{
    public const REGLE = 'cloture_financiere';

    /** Ce qui empêche de dire « tout est payé », du plus en amont au plus en aval. */
    public const RAISONS = [
        'sans_devis' => 'Le chantier n\'a pas de devis accepté.',
        'avenant_en_attente' => 'Un avenant attend encore une réponse.',
        'marche_non_facture' => 'Le marché n\'est pas facturé en entier : la dernière situation validée n\'est pas à 100 %.',
        'situation_a_facturer' => 'Une situation validée n\'a pas encore sa facture.',
        'facture_en_brouillon' => 'Une facture est encore en brouillon.',
        'facture_a_regler' => 'Une facture n\'est pas réglée en entier.',
    ];

    /**
     * Où en est le paiement du chantier.
     *
     * @param Chantier $chantier
     * @return array{tout_paye: bool, raisons: list<string>, marche_ttc: float|null, facture_ttc: float, encaisse_ttc: float, pourcentage_facture: float|null, pourcentage_paye: float|null}
     *     Les pourcentages se rapportent au marché TTC (devis accepté et avenants acceptés) ; rien sans marché.
     */
    public static function etat(Chantier $chantier): array
    {
        $devis = LignesMarche::devisAccepte($chantier);
        $duChantier = Facture::query()->where('chantier_id', $chantier->getKey());
        $comptees = (clone $duChantier)->where('type', '<>', Facture::AVOIR)->whereIn('statut', [Facture::EMISE, Facture::PAYEE]);
        $facture = self::cts((clone $comptees)->sum('total_ttc'));
        $encaisse = self::cts((clone $comptees)->sum('montant_regle'));

        $raisons = [];
        $marcheTtc = null;
        if ($devis === null) {
            $raisons[] = 'sans_devis';
        } else {
            $marche = MarcheDevis::pour($devis, null)['marche'];
            $marcheTtc = self::cts($marche['cumul_ttc']);
            if ((int) $marche['avenants_en_cours']['nombre'] > 0) {
                $raisons[] = 'avenant_en_attente';
            }
            $derniere = GestionSituations::derniereValidee((int) $chantier->getKey());
            if ($derniere === null || self::cts($derniere->cumul_ht) !== self::cts($marche['cumul_ht'])) {
                $raisons[] = 'marche_non_facture';
            }
            $facturees = (clone $duChantier)->where('type', Facture::SITUATION)->where('statut', '<>', Facture::ANNULEE)->pluck('situation_id')->all();
            if (SituationTravaux::query()->where('chantier_id', $chantier->getKey())->where('statut', SituationTravaux::VALIDEE)->whereNotIn('id', $facturees)->exists()) {
                $raisons[] = 'situation_a_facturer';
            }
            if ((clone $duChantier)->where('statut', Facture::BROUILLON)->exists()) {
                $raisons[] = 'facture_en_brouillon';
            }
            if ((clone $comptees)->where('statut', Facture::EMISE)->exists() || ! (clone $comptees)->exists()) {
                $raisons[] = 'facture_a_regler';
            }
        }

        return [
            'tout_paye' => $raisons === [],
            'raisons' => $raisons,
            'marche_ttc' => $marcheTtc === null ? null : $marcheTtc / 100,
            'facture_ttc' => $facture / 100,
            'encaisse_ttc' => $encaisse / 100,
            'pourcentage_facture' => self::pourcentage($facture, $marcheTtc),
            'pourcentage_paye' => self::pourcentage($encaisse, $marcheTtc),
        ];
    }

    /**
     * Les raisons qui demandent une confirmation avant de solder le chantier à la main.
     *
     * @param Chantier $chantier
     * @return list<string> Vide : pas de confirmation. Un chantier sans devis se solde sans confirmation.
     */
    public static function raisonsDeConfirmer(Chantier $chantier): array
    {
        $raisons = self::etat($chantier)['raisons'];

        return in_array('sans_devis', $raisons, true) ? [] : $raisons;
    }

    /**
     * Met le statut du chantier en accord avec ses paiements. À appeler dans
     * la même écriture qu'un paiement, qu'un avoir ou qu'une réception.
     *
     * @param Chantier $chantier
     * @param User|null $declencheur La personne dont le geste a déclenché le passage.
     * @param bool $retour Vrai après l'annulation d'un paiement : un chantier « Soldé » peut revenir à « Réceptionné ».
     * @return string|null Le nouveau statut, s'il a changé.
     */
    public static function suivre(Chantier $chantier, ?User $declencheur, bool $retour = false): ?string
    {
        $statut = (string) $chantier->statut;
        if ($statut !== 'receptionne' && ! ($retour && $statut === 'solde')) {
            return null;
        }
        $etat = self::etat($chantier);

        if ($statut === 'receptionne' && $etat['tout_paye']) {
            self::passer($chantier, 'solde', 'Tout est payé.', $declencheur);

            return 'solde';
        }
        // Un chantier soldé à la main, sans devis, n'a pas de facture : rien ne le ramène.
        if ($statut === 'solde' && ! $etat['tout_paye'] && ! in_array('sans_devis', $etat['raisons'], true)) {
            self::passer($chantier, 'receptionne', 'Un paiement a été annulé : tout n\'est plus payé.', $declencheur);

            return 'receptionne';
        }

        return null;
    }

    /**
     * Le passage fait par l'application : statut, historique et journal.
     *
     * @param Chantier $chantier
     * @param string $vers solde ou receptionne.
     * @param string $motif
     * @param User|null $declencheur
     * @return void
     */
    private static function passer(Chantier $chantier, string $vers, string $motif, ?User $declencheur): void
    {
        $depuis = (string) $chantier->statut;

        DB::transaction(function () use ($chantier, $depuis, $vers, $motif, $declencheur): void {
            $chantier->forceFill([
                'statut' => $vers,
                'statut_change_le' => now(),
                // De retour à « Réceptionné », la date du solde est effacée : elle sera reposée au prochain solde.
                'solde_le' => $vers === 'solde' ? now() : null,
            ])->save();

            $ligne = new ChantierStatut();
            $ligne->forceFill([
                'chantier_id' => $chantier->getKey(),
                'statut_depuis' => $depuis,
                'statut_vers' => $vers,
                'motif' => $motif,
                'auteur_id' => $declencheur?->getKey(),
                'change_le' => now(),
            ])->save();

            OrigineAction::systeme(self::REGLE, fn () => activity()
                ->performedOn($chantier)
                ->event('statut')
                ->withProperties([
                    'de' => $depuis,
                    'vers' => $vers,
                    'motif' => $motif,
                    'retour_arriere' => $vers === 'receptionne',
                    'declenche_par' => $declencheur?->getKey(),
                ])
                ->log(sprintf('Chantier %s : %s → %s.', $chantier->numero, StatutsChantier::libelle($depuis), StatutsChantier::libelle($vers))));
        });
    }

    /**
     * @param int $montant En centimes.
     * @param int|null $marche En centimes.
     * @return float|null De 0 à 100, à une décimale ; rien sans marché.
     */
    private static function pourcentage(int $montant, ?int $marche): ?float
    {
        if ($marche === null || $marche <= 0) {
            return null;
        }

        return max(0.0, min(100.0, round($montant * 100 / $marche, 1)));
    }

    /**
     * @param mixed $montant
     * @return int
     */
    private static function cts(mixed $montant): int
    {
        return (int) round(((float) $montant) * 100);
    }
}
