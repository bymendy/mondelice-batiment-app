<?php

namespace App\Services\Factures;

use App\Models\Facture;
use App\Models\Paiement;
use App\Models\User;
use App\Services\Devis\AutomatisationsDevis;
use App\Services\Situations\GestionSituations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Le règlement des factures (tâche 3.14, lot B, règles du 23 décembre 2026).
 *
 *  - Un paiement porte sur une facture émise, d'acompte ou de situation.
 *  - Plusieurs paiements sont possibles ; le reste dû est le total moins les
 *    paiements. Pas de trop-perçu.
 *  - Quand le reste dû tombe à zéro, la facture passe à « Payée ».
 *  - Un paiement ne s'efface pas : il s'annule, avec un motif. La facture
 *    redevient « Émise » s'il reste un solde.
 *  - Une facture contestée se marque « en litige » : ses rappels sont suspendus.
 *  - Chaque paiement saisi ou annulé remet le cycle des rappels à zéro.
 */
class GestionReglements
{
    /**
     * Ce qui reste à régler sur une facture, en centimes.
     *
     * @param Facture $facture
     * @return int
     */
    public static function resteDu(Facture $facture): int
    {
        return GestionSituations::cts($facture->total_ttc) - GestionSituations::cts($facture->montant_regle);
    }

    /**
     * Enregistre un paiement reçu.
     *
     * @param Facture $facture
     * @param array{date_paiement?: string|null, montant: mixed, mode: string, reference?: string|null, notes?: string|null} $donnees
     * @param User $auteur
     * @return Paiement
     *
     * @throws ValidationException
     */
    public function enregistrer(Facture $facture, array $donnees, User $auteur): Paiement
    {
        return DB::transaction(function () use ($facture, $donnees, $auteur): Paiement {
            $facture = Facture::query()->whereKey($facture->getKey())->lockForUpdate()->firstOrFail();
            $this->exigerReglable($facture);

            $aujourdhui = AutomatisationsDevis::aujourdhui()->toDateString();
            $date = empty($donnees['date_paiement']) ? $aujourdhui : Carbon::parse($donnees['date_paiement'], AutomatisationsDevis::fuseau())->toDateString();
            if ($date > $aujourdhui) {
                throw ValidationException::withMessages(['date_paiement' => 'La date d\'un paiement n\'est pas dans le futur.']);
            }
            if ($date < $facture->date_facture->toDateString()) {
                throw ValidationException::withMessages(['date_paiement' => sprintf('Le paiement ne vient pas avant la date de la facture (%s).', $facture->date_facture->format('d/m/Y'))]);
            }

            $montant = GestionSituations::cts($donnees['montant']);
            $reste = self::resteDu($facture);
            if ($montant <= 0) {
                throw ValidationException::withMessages(['montant' => 'Le montant d\'un paiement est positif.']);
            }
            if ($montant > $reste) {
                throw ValidationException::withMessages(['montant' => sprintf('Le montant dépasse le reste dû (%s €). Un trop-perçu ne se saisit pas.', number_format($reste / 100, 2, ',', ' '))]);
            }

            $reference = trim((string) ($donnees['reference'] ?? ''));
            $notes = trim((string) ($donnees['notes'] ?? ''));
            $paiement = new Paiement();
            $paiement->forceFill([
                'facture_id' => $facture->getKey(),
                'date_paiement' => $date,
                'montant' => $montant / 100,
                'mode' => $donnees['mode'],
                'reference' => $reference === '' ? null : $reference,
                'notes' => $notes === '' ? null : $notes,
                'statut' => Paiement::ACTIF,
                'saisi_par' => $auteur->getKey(),
            ])->save();

            $this->recalculer($facture);
            $this->journal($facture, 'paiement_enregistre', $auteur, [
                'paiement_id' => $paiement->getKey(), 'montant' => $montant / 100, 'mode' => $donnees['mode'], 'date_paiement' => $date,
            ], sprintf('Facture %s : paiement de %s € enregistré.', $facture->numero, number_format($montant / 100, 2, ',', ' ')));
            // Tâche 3.15, lot C : un chantier réceptionné dont tout est payé passe à « Soldé ».
            $this->cloture($facture, $auteur);

            return $paiement;
        });
    }

    /**
     * Annule un paiement saisi par erreur. Il reste visible.
     *
     * @param Paiement $paiement
     * @param string|null $motif Obligatoire.
     * @param User $auteur
     * @return Facture La facture, remise à jour.
     *
     * @throws ValidationException
     */
    public function annuler(Paiement $paiement, ?string $motif, User $auteur): Facture
    {
        $motif = trim((string) $motif);

        return DB::transaction(function () use ($paiement, $motif, $auteur): Facture {
            $facture = Facture::query()->whereKey($paiement->facture_id)->lockForUpdate()->firstOrFail();
            $paiement = Paiement::query()->whereKey($paiement->getKey())->lockForUpdate()->firstOrFail();
            if ((string) $paiement->statut !== Paiement::ACTIF) {
                throw ValidationException::withMessages(['paiement' => 'Ce paiement est déjà annulé.']);
            }
            if ($motif === '') {
                throw ValidationException::withMessages(['motif' => 'Un motif est obligatoire pour annuler un paiement.']);
            }

            $paiement->forceFill(['statut' => Paiement::ANNULE, 'annule_le' => now(), 'annule_par' => $auteur->getKey(), 'annule_motif' => $motif])->save();
            $this->recalculer($facture);
            $this->journal($facture, 'paiement_annule', $auteur, [
                'paiement_id' => $paiement->getKey(), 'montant' => (float) $paiement->montant, 'motif' => $motif,
            ], sprintf('Facture %s : paiement de %s € annulé.', $facture->numero, number_format((float) $paiement->montant, 2, ',', ' ')));
            // Tâche 3.15, lot C : un chantier soldé dont un paiement est annulé revient à « Réceptionné ».
            $this->cloture($facture, $auteur, true);

            return $facture;
        });
    }

    /**
     * Marque une facture « en litige » : ses rappels de règlement sont suspendus.
     *
     * @param Facture $facture
     * @param string|null $motif Obligatoire.
     * @param User $auteur
     * @return Facture
     *
     * @throws ValidationException
     */
    public function signalerLitige(Facture $facture, ?string $motif, User $auteur): Facture
    {
        $motif = trim((string) $motif);

        return DB::transaction(function () use ($facture, $motif, $auteur): Facture {
            $facture = Facture::query()->whereKey($facture->getKey())->lockForUpdate()->firstOrFail();
            $this->exigerReglable($facture);
            if ($facture->litige) {
                throw ValidationException::withMessages(['facture' => 'Cette facture est déjà en litige.']);
            }
            if ($motif === '') {
                throw ValidationException::withMessages(['motif' => 'Un motif est obligatoire pour signaler un litige.']);
            }

            $facture->forceFill(['litige' => true, 'litige_motif' => $motif, 'litige_le' => now(), 'litige_par' => $auteur->getKey()])->save();
            $this->journal($facture, 'facture_litige', $auteur, ['motif' => $motif], sprintf('Facture %s : litige signalé.', $facture->numero));

            return $facture;
        });
    }

    /**
     * Lève le litige : les rappels reprennent, depuis le début du cycle.
     *
     * @param Facture $facture
     * @param User $auteur
     * @return Facture
     *
     * @throws ValidationException
     */
    public function leverLitige(Facture $facture, User $auteur): Facture
    {
        return DB::transaction(function () use ($facture, $auteur): Facture {
            $facture = Facture::query()->whereKey($facture->getKey())->lockForUpdate()->firstOrFail();
            if (! $facture->litige) {
                throw ValidationException::withMessages(['facture' => 'Cette facture n\'est pas en litige.']);
            }

            $motif = $facture->litige_motif;
            $facture->forceFill(['litige' => false, 'litige_motif' => null, 'litige_le' => null, 'litige_par' => null, 'rappel_niveau' => 0, 'rappel_le' => null])->save();
            $this->journal($facture, 'facture_litige_leve', $auteur, ['motif' => $motif], sprintf('Facture %s : litige levé.', $facture->numero));

            return $facture;
        });
    }

    /**
     * Refait le montant réglé, le statut et la date de solde d'une facture,
     * et remet le cycle des rappels à zéro.
     *
     * @param Facture $facture
     * @return void
     */
    private function recalculer(Facture $facture): void
    {
        $actifs = Paiement::query()->where('facture_id', $facture->getKey())->where('statut', Paiement::ACTIF)->get();
        $regle = (int) $actifs->sum(fn (Paiement $p): int => GestionSituations::cts($p->montant));
        $soldee = $regle > 0 && $regle >= GestionSituations::cts($facture->total_ttc);

        $facture->forceFill([
            'montant_regle' => $regle / 100,
            'statut' => $soldee ? Facture::PAYEE : Facture::EMISE,
            // La date de solde : celle du dernier paiement.
            'payee_le' => $soldee ? $actifs->max(fn (Paiement $p): string => $p->date_paiement->toDateString()) : null,
            'rappel_niveau' => 0,
            'rappel_le' => null,
        ]);
        if ($soldee) {
            // Une facture réglée n'est plus en litige.
            $facture->forceFill(['litige' => false, 'litige_motif' => null, 'litige_le' => null, 'litige_par' => null]);
        }
        $facture->save();
    }

    /**
     * @param Facture $facture
     * @return void
     *
     * @throws ValidationException
     */
    private function exigerReglable(Facture $facture): void
    {
        if ((string) $facture->type === Facture::AVOIR) {
            throw ValidationException::withMessages(['facture' => 'Un avoir ne se règle pas.']);
        }
        if ((string) $facture->statut !== Facture::EMISE) {
            throw ValidationException::withMessages([
                'facture' => (string) $facture->statut === Facture::PAYEE
                    ? 'Cette facture est déjà réglée en entier.'
                    : sprintf('Seule une facture « %s » se règle. Celle-ci est « %s ».', Facture::STATUTS[Facture::EMISE], Facture::STATUTS[(string) $facture->statut] ?? $facture->statut),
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
                'numero' => $facture->numero,
                'statut' => (string) $facture->statut,
                'total_ttc' => (float) $facture->total_ttc,
                'montant_regle' => (float) $facture->montant_regle,
            ] + $plus)
            ->log($phrase);
    }

    /**
     * Ce qui est exigible maintenant, en centimes : le reste dû, sans la
     * retenue de garantie (lot C). La retenue devient exigible à sa
     * libération, un an après la réception : tâche 3.15.
     *
     * Tâche 3.15, lot A : une retenue libérée est exigible.
     *
     * @param Facture $facture
     * @param Carbon|null $aujourdhui Jour de référence (aujourd'hui par défaut).
     * @return int Jamais négatif.
     */
    public static function resteExigible(Facture $facture, ?Carbon $aujourdhui = null): int
    {
        $retenue = max(0, GestionSituations::cts($facture->retenue_montant));
        if ($retenue > 0 && LiberationRetenue::pourFacture($facture, $aujourdhui) !== null) {
            $retenue = 0;
        }

        return max(0, self::resteDu($facture) - $retenue);
    }

    /**
     * Met le statut du chantier en accord avec ses paiements (tâche 3.15, lot C).
     *
     * @param Facture $facture
     * @param User $auteur La personne dont le geste déclenche le passage.
     * @param bool $retour Vrai après l'annulation d'un paiement.
     * @return void
     */
    private function cloture(Facture $facture, User $auteur, bool $retour = false): void
    {
        $chantier = \App\Models\Chantier::query()->find($facture->chantier_id);
        if ($chantier !== null) {
            \App\Services\Chantiers\ClotureFinanciere::suivre($chantier, $auteur, $retour);
        }
    }
}
