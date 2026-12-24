<?php

namespace App\Services\Factures;

use App\Models\Chantier;
use App\Models\Devis;
use App\Models\Facture;
use App\Models\User;
use App\Services\Devis\AutomatisationsDevis;
use App\Services\Situations\GestionSituations;
use App\Services\Situations\LignesMarche;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * La libération de la retenue de garantie (tâche 3.15, lot A, règles du 24 décembre 2026).
 *
 * La retenue d'un chantier est libérée dans trois cas :
 *  - l'échéance légale est passée, sans opposition du client : un an après
 *    la réception, avec ou sans réserves (loi du 16 juillet 1971, article 2) ;
 *  - quelqu'un l'a libérée à la main, avant l'échéance ;
 *  - une caution bancaire a remplacé la retenue.
 *
 * L'échéance légale se calcule à chaque lecture : corriger la date de
 * réception la déplace. Un marché public n'a pas de libération automatique.
 * Une opposition du client suspend la libération automatique.
 *
 * La libération vaut pour tout le chantier. Elle ne change aucun montant :
 * elle rend exigible ce qui était retenu.
 *
 * Ce service travaille dans l'entreprise courante.
 */
final class LiberationRetenue
{
    public const ECHEANCE = 'echeance';

    public const MANUELLE = 'manuelle';

    public const CAUTION = 'caution';

    /**
     * L'échéance légale : un an après la réception.
     *
     * @param Chantier $chantier
     * @param string|null $typeMarche prive ou public.
     * @return string|null AAAA-MM-JJ ; rien sans réception, ni pour un marché public.
     */
    public static function echeance(Chantier $chantier, ?string $typeMarche): ?string
    {
        if ($chantier->receptionne_le === null || $typeMarche === 'public') {
            return null;
        }

        return Carbon::parse($chantier->receptionne_le->toDateString(), AutomatisationsDevis::fuseau())->addYearNoOverflow()->toDateString();
    }

    /**
     * Où en est la libération de la retenue du chantier.
     *
     * @param Chantier $chantier
     * @param string|null $typeMarche prive ou public.
     * @param Carbon|null $aujourdhui Jour de référence (aujourd'hui par défaut).
     * @return array{liberee: bool, liberee_le: string|null, origine: string|null, echeance_le: string|null, prevue_le: string|null}
     *     `prevue_le` : le jour où la retenue sera libérée toute seule, si elle ne l'est pas encore.
     */
    public static function etat(Chantier $chantier, ?string $typeMarche, ?Carbon $aujourdhui = null): array
    {
        $jour = ($aujourdhui ?? AutomatisationsDevis::aujourdhui())->toDateString();
        $echeance = self::echeance($chantier, $typeMarche);
        $etat = ['liberee' => false, 'liberee_le' => null, 'origine' => null, 'echeance_le' => $echeance, 'prevue_le' => null];

        // Libérée à la main, ou par une caution : la date enregistrée fait foi.
        if ($chantier->retenue_liberee_le !== null) {
            return ['liberee' => true, 'liberee_le' => $chantier->retenue_liberee_le->toDateString(), 'origine' => (string) $chantier->retenue_liberation_origine] + $etat;
        }
        // L'opposition du client suspend la libération automatique.
        if ($chantier->retenue_opposition || $echeance === null) {
            return $etat;
        }
        // Une opposition levée après l'échéance : la retenue est libérée le jour de la levée.
        $levee = $chantier->retenue_opposition_levee_le?->toDateString();
        $date = $levee !== null && $levee > $echeance ? $levee : $echeance;
        if ($date <= $jour) {
            return ['liberee' => true, 'liberee_le' => $date, 'origine' => self::ECHEANCE] + $etat;
        }

        return ['prevue_le' => $date] + $etat;
    }

    /**
     * @param Chantier $chantier
     * @param string|null $typeMarche
     * @param Carbon|null $aujourdhui
     * @return string|null Le jour de la libération, si la retenue est libérée.
     */
    public static function date(Chantier $chantier, ?string $typeMarche, ?Carbon $aujourdhui = null): ?string
    {
        return self::etat($chantier, $typeMarche, $aujourdhui)['liberee_le'];
    }

    /**
     * Le jour où la retenue de cette facture a été libérée.
     *
     * @param Facture $facture
     * @param Carbon|null $aujourdhui
     * @return string|null Rien : la facture n'a pas de retenue, ou sa retenue n'est pas libérée.
     */
    public static function pourFacture(Facture $facture, ?Carbon $aujourdhui = null): ?string
    {
        if (GestionSituations::cts($facture->retenue_montant) <= 0 || $facture->chantier === null) {
            return null;
        }

        return self::date($facture->chantier, $facture->devis?->type_marche, $aujourdhui);
    }

    /**
     * Libère la retenue à la main, avant l'échéance légale. Lève l'opposition s'il y en a une.
     *
     * @param Chantier $chantier
     * @param string|null $date AAAA-MM-JJ ; aujourd'hui par défaut.
     * @param User $auteur
     * @return Chantier
     *
     * @throws ValidationException
     */
    public function liberer(Chantier $chantier, ?string $date, User $auteur): Chantier
    {
        $devis = $this->devis($chantier);
        if (self::etat($chantier, $devis->type_marche)['liberee']) {
            throw ValidationException::withMessages(['chantier' => 'La retenue de garantie de ce chantier est déjà libérée.']);
        }
        $aujourdhui = AutomatisationsDevis::aujourdhui()->toDateString();
        $jour = $date ?? $aujourdhui;
        if ($jour > $aujourdhui) {
            throw ValidationException::withMessages(['date' => 'La date de libération ne peut pas être dans le futur.']);
        }
        $opposition = (bool) $chantier->retenue_opposition;

        DB::transaction(function () use ($chantier, $jour, $auteur, $opposition): void {
            $chantier->forceFill([
                'retenue_liberee_le' => $jour,
                'retenue_liberation_origine' => self::MANUELLE,
                'retenue_liberee_par' => $auteur->getKey(),
                'retenue_opposition' => false,
                'retenue_opposition_motif' => null,
                'retenue_opposition_le' => null,
                'retenue_opposition_levee_le' => $opposition ? $jour : $chantier->retenue_opposition_levee_le,
            ])->save();
            activity()
                ->performedOn($chantier)
                ->causedBy($auteur)
                ->event('retenue_liberee')
                ->withProperties(['origine' => self::MANUELLE, 'date' => $jour, 'opposition_levee' => $opposition])
                ->log(sprintf('Chantier %s : retenue de garantie libérée à la main%s.', $chantier->numero, $opposition ? ', opposition levée' : ''));
        });

        return $chantier;
    }

    /**
     * Annule une libération faite à la main, tant que l'échéance légale n'est pas passée.
     *
     * @param Chantier $chantier
     * @param string $motif
     * @param User $auteur
     * @return Chantier
     *
     * @throws ValidationException
     */
    public function annulerLiberation(Chantier $chantier, string $motif, User $auteur): Chantier
    {
        $devis = $this->devis($chantier);
        if ($chantier->retenue_liberee_le === null) {
            throw ValidationException::withMessages(['chantier' => 'La retenue de ce chantier n\'a pas été libérée à la main.']);
        }
        if ((string) $chantier->retenue_liberation_origine === self::CAUTION) {
            throw ValidationException::withMessages(['chantier' => 'La retenue est libérée par la caution bancaire : pour revenir en arrière, revenez à la retenue.']);
        }
        $echeance = self::echeance($chantier, $devis->type_marche);
        if ($echeance !== null && $echeance <= AutomatisationsDevis::aujourdhui()->toDateString()) {
            throw ValidationException::withMessages(['chantier' => 'L\'échéance légale est passée : la retenue est due, la libération ne s\'annule plus.']);
        }
        $date = $chantier->retenue_liberee_le->toDateString();

        DB::transaction(function () use ($chantier, $motif, $auteur, $date): void {
            $chantier->forceFill([
                'retenue_liberee_le' => null,
                'retenue_liberation_origine' => null,
                'retenue_liberee_par' => null,
                'retenue_alerte_niveau' => 0,
            ])->save();
            activity()
                ->performedOn($chantier)
                ->causedBy($auteur)
                ->event('retenue_liberation_annulee')
                ->withProperties(['date' => $date, 'motif' => $motif])
                ->log(sprintf('Chantier %s : libération de la retenue de garantie annulée.', $chantier->numero));
        });

        return $chantier;
    }

    /**
     * Note l'opposition du client à la libération. Elle suspend la libération automatique.
     *
     * @param Chantier $chantier
     * @param string $motif
     * @param User $auteur
     * @return Chantier
     *
     * @throws ValidationException
     */
    public function opposer(Chantier $chantier, string $motif, User $auteur): Chantier
    {
        $this->devis($chantier);
        if ($chantier->retenue_liberee_le !== null) {
            throw ValidationException::withMessages(['chantier' => 'La retenue de ce chantier est déjà libérée, à la main ou par une caution.']);
        }
        if ($chantier->retenue_opposition) {
            throw ValidationException::withMessages(['chantier' => 'Une opposition est déjà notée sur ce chantier.']);
        }

        DB::transaction(function () use ($chantier, $motif, $auteur): void {
            $chantier->forceFill([
                'retenue_opposition' => true,
                'retenue_opposition_motif' => $motif,
                'retenue_opposition_le' => now(),
                'retenue_opposition_levee_le' => null,
            ])->save();
            activity()
                ->performedOn($chantier)
                ->causedBy($auteur)
                ->event('retenue_opposition')
                ->withProperties(['motif' => $motif])
                ->log(sprintf('Chantier %s : opposition du client à la libération de la retenue de garantie.', $chantier->numero));
        });

        return $chantier;
    }

    /**
     * Lève l'opposition du client. Si l'échéance légale est passée, la retenue est libérée ce jour.
     *
     * @param Chantier $chantier
     * @param User $auteur
     * @return Chantier
     *
     * @throws ValidationException
     */
    public function leverOpposition(Chantier $chantier, User $auteur): Chantier
    {
        if (! $chantier->retenue_opposition) {
            throw ValidationException::withMessages(['chantier' => 'Aucune opposition n\'est notée sur ce chantier.']);
        }
        $motif = $chantier->retenue_opposition_motif;

        DB::transaction(function () use ($chantier, $auteur, $motif): void {
            $chantier->forceFill([
                'retenue_opposition' => false,
                'retenue_opposition_motif' => null,
                'retenue_opposition_le' => null,
                'retenue_opposition_levee_le' => AutomatisationsDevis::aujourdhui()->toDateString(),
            ])->save();
            activity()
                ->performedOn($chantier)
                ->causedBy($auteur)
                ->event('retenue_opposition_levee')
                ->withProperties(['motif' => $motif])
                ->log(sprintf('Chantier %s : opposition à la libération de la retenue levée.', $chantier->numero));
        });

        return $chantier;
    }

    /**
     * Suit la forme de la garantie : une caution libère ce qui était retenu ;
     * le retour à la retenue annule cette libération. À appeler dans la même
     * écriture que le changement de forme : le chantier n'est pas enregistré ici.
     *
     * @param Chantier $chantier Avec sa nouvelle forme, pas encore enregistrée.
     * @param User $auteur
     * @return void
     */
    public static function suivreForme(Chantier $chantier, User $auteur): void
    {
        if ((string) $chantier->retenue_forme === 'caution' && $chantier->retenue_liberee_le === null) {
            $chantier->forceFill([
                'retenue_liberee_le' => AutomatisationsDevis::aujourdhui()->toDateString(),
                'retenue_liberation_origine' => self::CAUTION,
                'retenue_liberee_par' => $auteur->getKey(),
                // La caution remplace la retenue : l'opposition ne porte plus sur les sommes retenues.
                'retenue_opposition' => false,
                'retenue_opposition_motif' => null,
                'retenue_opposition_le' => null,
            ]);
        } elseif ((string) $chantier->retenue_forme !== 'caution' && (string) $chantier->retenue_liberation_origine === self::CAUTION) {
            $chantier->forceFill([
                'retenue_liberee_le' => null,
                'retenue_liberation_origine' => null,
                'retenue_liberee_par' => null,
                'retenue_alerte_niveau' => 0,
            ]);
        }
    }

    /**
     * Ce qui reste retenu sur le chantier, en centimes : la part des retenues qui n'est pas encore réglée.
     *
     * @param Chantier $chantier
     * @return int
     */
    public static function resteRetenu(Chantier $chantier): int
    {
        return (int) Facture::query()
            ->where('chantier_id', $chantier->getKey())
            ->where('type', '<>', Facture::AVOIR)
            ->where('statut', Facture::EMISE)
            ->where('retenue_montant', '>', 0)
            ->get(['total_ttc', 'montant_regle', 'retenue_montant'])
            ->sum(fn (Facture $f): int => max(0, min(GestionSituations::cts($f->retenue_montant), GestionReglements::resteDu($f))));
    }

    /**
     * Le devis accepté du chantier, s'il prévoit une retenue de garantie.
     *
     * @param Chantier $chantier
     * @return Devis
     *
     * @throws ValidationException
     */
    private function devis(Chantier $chantier): Devis
    {
        $devis = LignesMarche::devisAccepte($chantier);
        if ($devis === null || (float) $devis->retenue_garantie_pct <= 0) {
            throw ValidationException::withMessages(['chantier' => 'Ce chantier n\'a pas de retenue de garantie.']);
        }

        return $devis;
    }
}
