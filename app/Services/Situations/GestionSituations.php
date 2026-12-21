<?php

namespace App\Services\Situations;

use App\Models\Chantier;
use App\Models\SituationLigne;
use App\Models\SituationTravaux;
use App\Models\User;
use App\Services\Chantiers\StatutsChantier;
use App\Services\Planning\GestionPlanning;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Les situations de travaux (tâche 3.13, règles du 18 décembre 2026).
 *
 *  - Une situation demande un chantier en travaux ou après, avec un devis accepté.
 *  - L'avancement se garde ligne par ligne, en pourcentage cumulé. On peut le
 *    saisir pour tout le marché, pour un lot, ou pour une ligne.
 *  - Un avancement ne recule pas, et ne dépasse pas 100 %.
 *  - Travaux de la période = cumul de cette situation - cumul de la
 *    situation validée précédente. La TVA suit le même calcul, par taux.
 *  - Une seule situation en préparation à la fois par chantier.
 *  - Valider fige les montants et attribue le numéro. Seule la dernière
 *    situation validée s'annule, avec un motif.
 */
class GestionSituations
{
    /**
     * Ouvre une situation en préparation : toutes les lignes du marché, avec
     * leur dernier pourcentage constaté.
     *
     * @param Chantier $chantier
     * @param array{date_situation?: string|null, notes?: string|null} $donnees
     * @param User $auteur
     * @return SituationTravaux
     *
     * @throws ValidationException
     */
    public function creer(Chantier $chantier, array $donnees, User $auteur): SituationTravaux
    {
        if (! in_array((string) $chantier->statut, array_merge(StatutsChantier::TRAVAUX, StatutsChantier::FIN), true)) {
            throw ValidationException::withMessages(['chantier' => 'Une situation se fait sur un chantier en travaux, ou après. Ce chantier n\'a pas encore démarré, ou il est annulé.']);
        }
        if (LignesMarche::devisAccepte($chantier) === null) {
            throw ValidationException::withMessages(['chantier' => 'Ce chantier n\'a pas de devis accepté : il n\'y a rien sur quoi mesurer un avancement. Faites un devis, marquez-le accepté : il se rattachera au chantier.']);
        }
        if (LignesMarche::pour($chantier) === []) {
            throw ValidationException::withMessages(['chantier' => 'Le devis de ce chantier n\'a aucune ligne.']);
        }
        $date = $this->date($chantier, $donnees['date_situation'] ?? null);

        return DB::transaction(function () use ($chantier, $donnees, $auteur, $date): SituationTravaux {
            // Une seule écriture à la fois sur les situations d'un chantier.
            Chantier::query()->whereKey($chantier->getKey())->lockForUpdate()->first();
            if (SituationTravaux::query()->where('chantier_id', $chantier->getKey())->where('statut', SituationTravaux::EN_PREPARATION)->exists()) {
                throw ValidationException::withMessages(['chantier' => 'Ce chantier a déjà une situation en préparation. Validez-la ou supprimez-la d\'abord.']);
            }

            $notes = trim((string) ($donnees['notes'] ?? ''));
            $situation = new SituationTravaux();
            $situation->forceFill([
                'chantier_id' => $chantier->getKey(),
                'statut' => SituationTravaux::EN_PREPARATION,
                'date_situation' => $date,
                'notes' => $notes === '' ? null : $notes,
                'cree_par' => $auteur->getKey(),
            ])->save();
            $this->synchroniser($situation, $chantier);
            $this->journal($situation, 'situation_creee', $auteur, [], 'Situation de travaux ouverte.');

            return $situation;
        });
    }

    /**
     * Modifie une situation en préparation : sa date, ses notes, ses pourcentages.
     *
     * Les pourcentages s'appliquent dans cet ordre : `tout`, puis `lots`,
     * puis `lignes`. Pour `tout` et `lots`, une ligne déjà plus avancée garde
     * son avancement. Pour une ligne donnée seule, un recul est refusé.
     *
     * @param SituationTravaux $situation
     * @param array{date_situation?: string|null, notes?: string|null, tout?: float|int|string|null, lots?: list<array{lot_id: int|null, pourcentage: float|int|string}>, lignes?: list<array{ligne_devis_id: int, pourcentage: float|int|string}>} $donnees
     * @param User $auteur
     * @return SituationTravaux
     *
     * @throws ValidationException
     */
    public function modifier(SituationTravaux $situation, array $donnees, User $auteur): SituationTravaux
    {
        $this->exigerStatut($situation, SituationTravaux::EN_PREPARATION, 'se modifie');
        $chantier = $situation->chantier;

        return DB::transaction(function () use ($situation, $chantier, $donnees, $auteur): SituationTravaux {
            if (array_key_exists('date_situation', $donnees) && $donnees['date_situation'] !== null) {
                $situation->date_situation = $this->date($chantier, (string) $donnees['date_situation']);
            }
            if (array_key_exists('notes', $donnees)) {
                $notes = trim((string) $donnees['notes']);
                $situation->notes = $notes === '' ? null : $notes;
            }
            $situation->save();
            $marche = collect($this->synchroniser($situation, $chantier))->keyBy('ligne_devis_id');
            $lignes = SituationLigne::query()->where('situation_id', $situation->getKey())->get()->keyBy(fn (SituationLigne $l): int => (int) $l->ligne_devis_id);

            // Le pourcentage voulu pour chaque ligne, en centièmes de pour cent.
            $voulu = [];
            if (($donnees['tout'] ?? null) !== null) {
                foreach ($lignes as $id => $ligne) {
                    $voulu[$id] = max(self::pct100($ligne->pourcentage_precedent), self::pct100($donnees['tout']));
                }
            }
            foreach ($donnees['lots'] ?? [] as $rang => $lot) {
                $lotId = ($lot['lot_id'] ?? null) === null ? null : (int) $lot['lot_id'];
                $duLot = $marche->filter(fn (array $m): bool => $m['lot_id'] === $lotId)->keys();
                if ($duLot->isEmpty()) {
                    throw ValidationException::withMessages(["lots.{$rang}.lot_id" => 'Ce lot n\'a aucune ligne dans le marché de ce chantier.']);
                }
                foreach ($duLot as $id) {
                    $voulu[$id] = max(self::pct100($lignes[$id]->pourcentage_precedent), self::pct100($lot['pourcentage']));
                }
            }
            foreach ($donnees['lignes'] ?? [] as $rang => $saisie) {
                $id = (int) $saisie['ligne_devis_id'];
                if (! isset($lignes[$id])) {
                    throw ValidationException::withMessages(["lignes.{$rang}.ligne_devis_id" => 'Cette ligne ne fait pas partie du marché de ce chantier.']);
                }
                if (self::pct100($saisie['pourcentage']) < self::pct100($lignes[$id]->pourcentage_precedent)) {
                    throw ValidationException::withMessages(["lignes.{$rang}.pourcentage" => sprintf('Un avancement ne recule pas : cette ligne était déjà à %s %% à la situation précédente.', rtrim(rtrim(number_format((float) $lignes[$id]->pourcentage_precedent, 2, ',', ''), '0'), ','))]);
                }
                $voulu[$id] = self::pct100($saisie['pourcentage']);
            }

            foreach ($voulu as $id => $pct100) {
                $ligne = $lignes[$id];
                $ligne->forceFill([
                    'pourcentage' => $pct100 / 100,
                    'montant_cumul' => LignesMarche::part(self::cts($ligne->montant_ligne), $pct100, 10000) / 100,
                ])->save();
            }
            $this->totaliser($situation);
            $this->journal($situation, 'situation_modifiee', $auteur, ['lignes_saisies' => count($voulu)], 'Situation de travaux modifiée.');

            return $situation;
        });
    }

    /**
     * Valide une situation : ses montants sont figés, elle reçoit son numéro.
     *
     * @param SituationTravaux $situation
     * @param User $auteur
     * @return SituationTravaux
     *
     * @throws ValidationException
     */
    public function valider(SituationTravaux $situation, User $auteur): SituationTravaux
    {
        $this->exigerStatut($situation, SituationTravaux::EN_PREPARATION, 'se valide');
        $chantier = $situation->chantier;

        return DB::transaction(function () use ($situation, $chantier, $auteur): SituationTravaux {
            Chantier::query()->whereKey($chantier->getKey())->lockForUpdate()->first();
            $situation->date_situation = $this->date($chantier, $situation->date_situation->toDateString());
            $this->synchroniser($situation, $chantier);
            $this->totaliser($situation);

            $nouveau = SituationLigne::query()->where('situation_id', $situation->getKey())->whereColumn('pourcentage', '>', 'pourcentage_precedent')->exists();
            if (! $nouveau) {
                throw ValidationException::withMessages(['situation' => 'Cette situation ne constate aucun avancement nouveau : elle ne se valide pas.']);
            }

            // Un numéro par chantier, jamais réutilisé : les situations annulées gardent le leur.
            $numero = ((int) SituationTravaux::query()->where('chantier_id', $chantier->getKey())->max('numero')) + 1;
            $situation->forceFill([
                'statut' => SituationTravaux::VALIDEE,
                'numero' => $numero,
                'validee_le' => now(),
                'validee_par' => $auteur->getKey(),
            ])->save();
            $this->journal($situation, 'situation_validee', $auteur, [], sprintf('Situation de travaux n° %d validée.', $numero));

            return $situation;
        });
    }

    /**
     * Annule la dernière situation validée du chantier. Elle reste visible.
     *
     * @param SituationTravaux $situation
     * @param string|null $motif Obligatoire.
     * @param User $auteur
     * @return SituationTravaux
     *
     * @throws ValidationException
     */
    public function annuler(SituationTravaux $situation, ?string $motif, User $auteur): SituationTravaux
    {
        $this->exigerStatut($situation, SituationTravaux::VALIDEE, 's\'annule');
        $motif = trim((string) $motif);
        if ($motif === '') {
            throw ValidationException::withMessages(['motif' => 'Un motif est obligatoire pour annuler une situation.']);
        }

        return DB::transaction(function () use ($situation, $motif, $auteur): SituationTravaux {
            Chantier::query()->whereKey($situation->chantier_id)->lockForUpdate()->first();
            $duChantier = SituationTravaux::query()->where('chantier_id', $situation->chantier_id);
            if ((int) (clone $duChantier)->where('statut', SituationTravaux::VALIDEE)->max('numero') !== (int) $situation->numero) {
                throw ValidationException::withMessages(['situation' => 'Seule la dernière situation validée s\'annule : les suivantes s\'appuient sur elle.']);
            }
            if ((clone $duChantier)->where('statut', SituationTravaux::EN_PREPARATION)->exists()) {
                throw ValidationException::withMessages(['situation' => 'Une situation en préparation s\'appuie sur celle-ci. Supprimez-la d\'abord.']);
            }
            // Tâche 3.14 : une situation facturée ne s'annule pas. Sa facture se supprime (brouillon) ou s'annule par un avoir d'abord.
            $facture = \App\Models\Facture::query()->where('situation_id', $situation->getKey())->where('statut', '<>', \App\Models\Facture::ANNULEE)->first();
            if ($facture !== null) {
                throw ValidationException::withMessages(['situation' => $facture->numero === null
                    ? 'Cette situation a une facture en brouillon. Supprimez ce brouillon d\'abord.'
                    : sprintf('Cette situation est facturée (facture %s). Annulez la facture par un avoir d\'abord.', $facture->numero)]);
            }

            $situation->forceFill([
                'statut' => SituationTravaux::ANNULEE,
                'annulee_le' => now(),
                'annulee_par' => $auteur->getKey(),
                'annulee_motif' => $motif,
            ])->save();
            $this->journal($situation, 'situation_annulee', $auteur, ['motif' => $motif], sprintf('Situation de travaux n° %d annulée.', (int) $situation->numero));

            return $situation;
        });
    }

    /**
     * Supprime une situation en préparation.
     *
     * @param SituationTravaux $situation
     * @param User $auteur
     * @return void
     *
     * @throws ValidationException
     */
    public function supprimer(SituationTravaux $situation, User $auteur): void
    {
        $this->exigerStatut($situation, SituationTravaux::EN_PREPARATION, 'se supprime');

        DB::transaction(function () use ($situation, $auteur): void {
            $this->journal($situation, 'situation_supprimee', $auteur, [], 'Situation de travaux en préparation supprimée.');
            $situation->delete();
        });
    }

    /**
     * La dernière situation validée du chantier.
     *
     * @param int $chantier
     * @return SituationTravaux|null
     */
    public static function derniereValidee(int $chantier): ?SituationTravaux
    {
        return SituationTravaux::query()->where('chantier_id', $chantier)->where('statut', SituationTravaux::VALIDEE)->orderByDesc('numero')->first();
    }

    /**
     * Met les lignes d'une situation en préparation à jour du marché : une
     * ligne arrivée depuis (un avenant accepté) est ajoutée, avec le dernier
     * pourcentage constaté. Puis les totaux sont refaits.
     *
     * @param SituationTravaux $situation
     * @param Chantier $chantier
     * @return list<array<string, mixed>> Les lignes du marché.
     */
    private function synchroniser(SituationTravaux $situation, Chantier $chantier): array
    {
        $marche = LignesMarche::pour($chantier);
        $precedente = self::derniereValidee((int) $chantier->getKey());
        $avant = $precedente === null ? collect() : SituationLigne::query()->where('situation_id', $precedente->getKey())->get()->keyBy(fn (SituationLigne $l): int => (int) $l->ligne_devis_id);
        $presentes = SituationLigne::query()->where('situation_id', $situation->getKey())->pluck('ligne_devis_id')->map(fn ($id): int => (int) $id)->all();

        foreach ($marche as $m) {
            if (in_array($m['ligne_devis_id'], $presentes, true)) {
                continue;
            }
            $deja = $avant[$m['ligne_devis_id']] ?? null;
            $ligne = new SituationLigne();
            $ligne->forceFill([
                'situation_id' => $situation->getKey(),
                'devis_id' => $m['devis_id'],
                'ligne_devis_id' => $m['ligne_devis_id'],
                'taux_tva' => $m['taux100'] / 100,
                'montant_ligne' => $m['montant_cts'] / 100,
                'pourcentage_precedent' => $deja === null ? 0 : $deja->pourcentage,
                'pourcentage' => $deja === null ? 0 : $deja->pourcentage,
                'montant_precedent' => $deja === null ? 0 : $deja->montant_cumul,
                'montant_cumul' => $deja === null ? 0 : $deja->montant_cumul,
            ])->save();
        }
        $this->totaliser($situation);

        return $marche;
    }

    /**
     * Refait les totaux d'une situation depuis ses lignes : le marché, le
     * cumul, la période, et la TVA de la période par taux.
     *
     * La TVA est calculée comme au devis : sur la base de chaque taux, devis
     * par devis. TVA de la période = TVA du cumul - TVA du cumul précédent.
     *
     * @param SituationTravaux $situation
     * @return void
     */
    private function totaliser(SituationTravaux $situation): void
    {
        $marche = 0;
        $cumul = 0;
        $precedent = 0;
        $groupes = []; // [devis][taux en centièmes de %] => [cumul, précédent]
        foreach (SituationLigne::query()->where('situation_id', $situation->getKey())->get() as $ligne) {
            $c = self::cts($ligne->montant_cumul);
            $p = self::cts($ligne->montant_precedent);
            $marche += self::cts($ligne->montant_ligne);
            $cumul += $c;
            $precedent += $p;
            $taux100 = self::pct100($ligne->taux_tva);
            $groupes[(int) $ligne->devis_id][$taux100] ??= [0, 0];
            $groupes[(int) $ligne->devis_id][$taux100][0] += $c;
            $groupes[(int) $ligne->devis_id][$taux100][1] += $p;
        }

        $parTaux = []; // taux => [base de la période, TVA de la période]
        foreach ($groupes as $duDevis) {
            foreach ($duDevis as $taux100 => [$c, $p]) {
                $parTaux[$taux100] ??= [0, 0];
                $parTaux[$taux100][0] += $c - $p;
                $parTaux[$taux100][1] += LignesMarche::part($c, $taux100, 10000) - LignesMarche::part($p, $taux100, 10000);
            }
        }
        krsort($parTaux);
        $tva = array_sum(array_map(fn (array $t): int => $t[1], $parTaux));

        $situation->forceFill([
            'marche_ht' => $marche / 100,
            'cumul_ht' => $cumul / 100,
            'precedent_ht' => $precedent / 100,
            'periode_ht' => ($cumul - $precedent) / 100,
            'periode_tva' => $tva / 100,
            'periode_ttc' => ($cumul - $precedent + $tva) / 100,
            'avancement_pct' => $marche > 0 ? round($cumul / $marche * 100, 2) : 0,
            'detail_tva' => array_map(
                fn (int $taux100, array $t): array => ['taux' => $taux100 / 100, 'base_ht' => $t[0] / 100, 'tva' => $t[1] / 100],
                array_keys($parTaux),
                array_values($parTaux)
            ),
        ])->save();
    }

    /**
     * La date d'une situation : pas dans le futur, pas avant la situation validée précédente.
     *
     * @param Chantier $chantier
     * @param string|null $valeur Aujourd'hui, si elle n'est pas donnée.
     * @return string
     *
     * @throws ValidationException
     */
    private function date(Chantier $chantier, ?string $valeur): string
    {
        $aujourdhui = Carbon::now(GestionPlanning::FUSEAU)->toDateString();
        $date = $valeur === null || $valeur === '' ? $aujourdhui : Carbon::parse($valeur, GestionPlanning::FUSEAU)->toDateString();
        if ($date > $aujourdhui) {
            throw ValidationException::withMessages(['date_situation' => 'La date d\'une situation n\'est pas dans le futur.']);
        }
        $precedente = self::derniereValidee((int) $chantier->getKey());
        if ($precedente !== null && $date < $precedente->date_situation->toDateString()) {
            throw ValidationException::withMessages(['date_situation' => sprintf('La date ne vient pas avant celle de la situation n° %d.', (int) $precedente->numero)]);
        }

        return $date;
    }

    /**
     * @param SituationTravaux $situation
     * @param string $attendu
     * @param string $action
     * @return void
     *
     * @throws ValidationException
     */
    private function exigerStatut(SituationTravaux $situation, string $attendu, string $action): void
    {
        if ((string) $situation->statut !== $attendu) {
            throw ValidationException::withMessages([
                'situation' => sprintf('Seule une situation « %s » %s. Celle-ci est « %s ».', SituationTravaux::STATUTS[$attendu], $action, SituationTravaux::STATUTS[(string) $situation->statut] ?? $situation->statut),
            ]);
        }
    }

    /**
     * @param mixed $montant En euros.
     * @return int En centimes.
     */
    public static function cts(mixed $montant): int
    {
        return (int) round(((float) $montant) * 100);
    }

    /**
     * @param mixed $pourcentage
     * @return int En centièmes de pour cent.
     */
    public static function pct100(mixed $pourcentage): int
    {
        return (int) round(((float) $pourcentage) * 100);
    }

    /**
     * @param SituationTravaux $situation
     * @param string $evenement
     * @param User $auteur
     * @param array<string, mixed> $plus
     * @param string $phrase
     * @return void
     */
    private function journal(SituationTravaux $situation, string $evenement, User $auteur, array $plus, string $phrase): void
    {
        activity()
            ->performedOn($situation)
            ->causedBy($auteur)
            ->event($evenement)
            ->withProperties([
                'chantier_id' => (int) $situation->chantier_id,
                'numero' => $situation->numero === null ? null : (int) $situation->numero,
                'statut' => (string) $situation->statut,
                'date_situation' => Carbon::parse($situation->date_situation)->toDateString(),
                'marche_ht' => (float) $situation->marche_ht,
                'cumul_ht' => (float) $situation->cumul_ht,
                'periode_ht' => (float) $situation->periode_ht,
                'periode_ttc' => (float) $situation->periode_ttc,
            ] + $plus)
            ->log($phrase);
    }
}
