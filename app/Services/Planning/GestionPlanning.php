<?php

namespace App\Services\Planning;

use App\Models\Chantier;
use App\Models\Intervention;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Le planning des interventions (tâche 3.11, lot PL1, règles du 18 décembre 2026).
 *
 *  - Une intervention = une personne, un chantier (ni annulé ni clos), un
 *    créneau. Pour une équipe, une intervention par personne, créées
 *    ensemble : tout ou rien.
 *  - Le créneau : la fin vient après le début ; 31 jours au plus.
 *  - Conflit : la même personne sur deux créneaux qui se chevauchent
 *    (interventions non annulées). C'est un avertissement : sans
 *    confirmation, la réponse est 409 ; avec, l'intervention est
 *    enregistrée et le conflit est écrit au journal.
 *  - Lot PL2 : planifier une personne pendant un congé validé donne le
 *    même avertissement. L'absence est dite sans son type.
 *  - Seule une intervention planifiée se modifie, s'annule (motif) ou se
 *    marque réalisée (quand son créneau a commencé).
 *  - Seule une intervention planifiée et à venir se supprime.
 *  - Planifier ne change pas le statut du chantier.
 */
class GestionPlanning
{
    public const FUSEAU = 'Europe/Paris';

    public const DUREE_MAX_JOURS = 31;

    /**
     * Un instant donné par l'utilisateur, ramené au fuseau de l'application.
     * Sans décalage horaire dans la valeur, l'heure est celle de Paris.
     *
     * @param string $valeur
     * @return Carbon
     */
    public static function instant(string $valeur): Carbon
    {
        return Carbon::parse($valeur, self::FUSEAU)->setTimezone((string) config('app.timezone'));
    }

    /**
     * Planifie une intervention par personne. Tout ou rien.
     *
     * @param Chantier $chantier
     * @param list<int> $personnes
     * @param Carbon $debut
     * @param Carbon $fin
     * @param string|null $notes
     * @param bool $confirmation Le conflit a-t-il été confirmé ?
     * @param User $auteur
     * @return Collection<int, Intervention>
     *
     * @throws ValidationException
     * @throws HttpResponseException 409 si un conflit n'est pas confirmé.
     */
    public function planifier(Chantier $chantier, array $personnes, Carbon $debut, Carbon $fin, ?string $notes, bool $confirmation, User $auteur): Collection
    {
        $this->exigerChantierOuvert($chantier);
        $this->exigerCreneau($debut, $fin);
        $equipe = $this->personnes($personnes, (string) $chantier->tenant_id);

        $conflits = [];
        $absences = [];
        foreach ($equipe as $personne) {
            $trouves = $this->conflits((int) $personne->getKey(), $debut, $fin, null);
            if ($trouves->isNotEmpty()) {
                $conflits[(int) $personne->getKey()] = $trouves;
            }
            $conges = GestionConges::absencesPendant((int) $personne->getKey(), $debut, $fin);
            if ($conges->isNotEmpty()) {
                $absences[(int) $personne->getKey()] = $conges;
            }
        }
        $this->exigerConfirmation($conflits, $equipe->keyBy(fn (User $u): int => (int) $u->getKey()), $confirmation, $absences);

        return DB::transaction(function () use ($chantier, $equipe, $debut, $fin, $notes, $auteur, $conflits, $absences): Collection {
            return $equipe->map(function (User $personne) use ($chantier, $debut, $fin, $notes, $auteur, $conflits, $absences): Intervention {
                $intervention = new Intervention([
                    'chantier_id' => $chantier->getKey(),
                    'utilisateur_id' => $personne->getKey(),
                    'debut_le' => $debut,
                    'fin_le' => $fin,
                    'notes' => $notes,
                ]);
                $intervention->forceFill(['cree_par' => $auteur->getKey()])->save();
                $enConflit = $conflits[(int) $personne->getKey()] ?? collect();

                activity()
                    ->performedOn($intervention)
                    ->causedBy($auteur)
                    ->event('created')
                    ->withProperties($this->proprietes($intervention) + [
                        // Un conflit confirmé reste visible dans le journal.
                        'conflit_confirme' => $enConflit->isNotEmpty() || isset($absences[(int) $personne->getKey()]),
                        'en_conflit_avec' => $enConflit->map(fn (Intervention $i): int => (int) $i->getKey())->values()->all(),
                        // Lot PL2 : planifiée pendant un congé validé, en connaissance de cause.
                        'pendant_absence' => isset($absences[(int) $personne->getKey()]),
                    ])
                    ->log(sprintf('Intervention planifiée : %s sur le chantier %s.', $personne->name, $chantier->numero));

                return $intervention;
            })->values();
        });
    }

    /**
     * Modifie une intervention planifiée : chantier, personne, créneau, notes.
     *
     * @param Intervention $intervention
     * @param array{chantier_id?: int, utilisateur_id?: int, debut_le?: Carbon, fin_le?: Carbon, notes?: string|null} $donnees
     * @param bool $confirmation
     * @param User $auteur
     * @return Intervention
     *
     * @throws ValidationException
     * @throws HttpResponseException 409 si un nouveau conflit n'est pas confirmé.
     */
    public function modifier(Intervention $intervention, array $donnees, bool $confirmation, User $auteur): Intervention
    {
        $this->exigerPlanifiee($intervention, 'se modifie');

        if (array_key_exists('chantier_id', $donnees) && (int) $donnees['chantier_id'] !== (int) $intervention->chantier_id) {
            $chantier = Chantier::query()->find($donnees['chantier_id']);
            if ($chantier === null) {
                throw ValidationException::withMessages(['chantier_id' => 'Ce chantier n\'existe pas.']);
            }
            $this->exigerChantierOuvert($chantier);
        }
        $personne = null;
        if (array_key_exists('utilisateur_id', $donnees)) {
            $personne = $this->personnes([(int) $donnees['utilisateur_id']], (string) $intervention->tenant_id, 'utilisateur_id')->first();
        }

        $debut = $donnees['debut_le'] ?? $intervention->debut_le;
        $fin = $donnees['fin_le'] ?? $intervention->fin_le;
        $this->exigerCreneau($debut, $fin);

        // Le conflit n'est recherché que si la personne ou le créneau change.
        $personneId = (int) ($personne?->getKey() ?? $intervention->utilisateur_id);
        $bouge = $personneId !== (int) $intervention->utilisateur_id || ! $debut->equalTo($intervention->debut_le) || ! $fin->equalTo($intervention->fin_le);
        $trouves = $bouge ? $this->conflits($personneId, $debut, $fin, (int) $intervention->getKey()) : collect();
        $conges = $bouge ? GestionConges::absencesPendant($personneId, $debut, $fin) : collect();
        if ($trouves->isNotEmpty() || $conges->isNotEmpty()) {
            $qui = $personne ?? $intervention->utilisateur;
            $this->exigerConfirmation(
                $trouves->isNotEmpty() ? [$personneId => $trouves] : [],
                collect([$personneId => $qui]),
                $confirmation,
                $conges->isNotEmpty() ? [$personneId => $conges] : []
            );
        }

        return DB::transaction(function () use ($intervention, $donnees, $debut, $fin, $trouves, $conges, $auteur): Intervention {
            $avant = $this->proprietes($intervention);
            $intervention->fill(array_intersect_key($donnees, array_flip(['chantier_id', 'utilisateur_id', 'notes'])));
            $intervention->fill(['debut_le' => $debut, 'fin_le' => $fin]);
            if (! $intervention->isDirty()) {
                return $intervention;
            }
            $notes = $intervention->isDirty('notes');
            $intervention->save();
            $apres = $this->proprietes($intervention);
            $changes = array_filter($apres, fn (mixed $valeur, string $cle): bool => $avant[$cle] !== $valeur, ARRAY_FILTER_USE_BOTH);

            activity()
                ->performedOn($intervention)
                ->causedBy($auteur)
                ->event('updated')
                ->withProperties([
                    // Tâche 3.15, lot E : le chantier de l'intervention, et celui d'avant si elle a changé de chantier (fil du chantier).
                    'chantier_id' => $apres['chantier_id'],
                    'chantier_avant_id' => $avant['chantier_id'],
                    'avant' => array_intersect_key($avant, $changes),
                    'apres' => $changes,
                    // Les notes ne sont pas recopiées au journal.
                    'notes_modifiees' => $notes,
                    'conflit_confirme' => $trouves->isNotEmpty() || $conges->isNotEmpty(),
                    'en_conflit_avec' => $trouves->map(fn (Intervention $i): int => (int) $i->getKey())->values()->all(),
                    'pendant_absence' => $conges->isNotEmpty(),
                ])
                ->log('Intervention modifiée.');

            return $intervention;
        });
    }

    /**
     * Annule une intervention planifiée. Motif obligatoire.
     *
     * @param Intervention $intervention
     * @param string|null $motif
     * @param User $auteur
     * @return Intervention
     *
     * @throws ValidationException
     */
    public function annuler(Intervention $intervention, ?string $motif, User $auteur): Intervention
    {
        $this->exigerPlanifiee($intervention, 's\'annule');
        $motif = trim((string) $motif);
        if ($motif === '') {
            throw ValidationException::withMessages(['motif' => 'Un motif est obligatoire pour annuler une intervention.']);
        }

        return DB::transaction(function () use ($intervention, $motif, $auteur): Intervention {
            $intervention->forceFill([
                'statut' => Intervention::ANNULEE,
                'annulee_le' => now(),
                'annulee_par' => $auteur->getKey(),
                'annulee_motif' => $motif,
            ])->save();

            activity()
                ->performedOn($intervention)
                ->causedBy($auteur)
                ->event('intervention_annulee')
                ->withProperties($this->proprietes($intervention) + ['motif' => $motif])
                ->log('Intervention annulée.');

            return $intervention;
        });
    }

    /**
     * Marque réalisée une intervention planifiée dont le créneau a commencé.
     *
     * @param Intervention $intervention
     * @param User $auteur
     * @return Intervention
     *
     * @throws ValidationException
     */
    public function realiser(Intervention $intervention, User $auteur): Intervention
    {
        $this->exigerPlanifiee($intervention, 'se marque réalisée');
        if ($intervention->debut_le->greaterThan(now())) {
            throw ValidationException::withMessages(['intervention' => 'Cette intervention n\'a pas encore commencé : elle ne peut pas être réalisée.']);
        }

        return DB::transaction(function () use ($intervention, $auteur): Intervention {
            $intervention->forceFill(['statut' => Intervention::REALISEE, 'realisee_le' => now()])->save();

            activity()
                ->performedOn($intervention)
                ->causedBy($auteur)
                ->event('intervention_realisee')
                ->withProperties($this->proprietes($intervention))
                ->log('Intervention réalisée.');

            return $intervention;
        });
    }

    /**
     * Supprime une intervention planifiée et à venir. Sinon, on l'annule.
     *
     * @param Intervention $intervention
     * @param User $auteur
     * @return void
     *
     * @throws ValidationException
     */
    public function supprimer(Intervention $intervention, User $auteur): void
    {
        if ((string) $intervention->statut !== Intervention::PLANIFIEE || ! $intervention->debut_le->greaterThan(now())) {
            throw ValidationException::withMessages(['intervention' => 'Seule une intervention planifiée et à venir se supprime. Sinon, annulez-la.']);
        }
        // Tâche 3.12 : des heures pointées y sont rattachées.
        if (\App\Models\Pointage::query()->where('intervention_id', $intervention->getKey())->exists()) {
            throw ValidationException::withMessages(['intervention' => 'Cette intervention porte des pointages : elle ne se supprime pas. Annulez-la.']);
        }

        DB::transaction(function () use ($intervention, $auteur): void {
            $proprietes = $this->proprietes($intervention);
            $intervention->delete();

            activity()
                ->performedOn($intervention)
                ->causedBy($auteur)
                ->event('deleted')
                ->withProperties($proprietes)
                ->log('Intervention supprimée.');
        });
    }

    /**
     * Les interventions non annulées de la personne qui chevauchent le créneau.
     * Deux créneaux qui se touchent (l'un finit quand l'autre commence) ne se chevauchent pas.
     *
     * @param int $personne
     * @param Carbon $debut
     * @param Carbon $fin
     * @param int|null $sauf Intervention à ignorer (celle qu'on modifie).
     * @return Collection<int, Intervention>
     */
    public function conflits(int $personne, Carbon $debut, Carbon $fin, ?int $sauf): Collection
    {
        return Intervention::query()
            ->with('chantier')
            ->where('utilisateur_id', $personne)
            ->where('statut', '!=', Intervention::ANNULEE)
            ->where('debut_le', '<', $fin)
            ->where('fin_le', '>', $debut)
            ->when($sauf !== null, fn ($q) => $q->whereKeyNot($sauf))
            ->orderBy('debut_le')
            ->get();
    }

    /**
     * @param array<int, Collection<int, Intervention>> $conflits Par personne.
     * @param Collection<int, User|null> $equipe Par identifiant.
     * @param bool $confirmation
     * @param array<int, Collection<int, \App\Models\Conge>> $absences Congés validés, par personne (lot PL2).
     * @return void
     *
     * @throws HttpResponseException 409 si un conflit n'est pas confirmé.
     */
    private function exigerConfirmation(array $conflits, Collection $equipe, bool $confirmation, array $absences = []): void
    {
        if (($conflits === [] && $absences === []) || $confirmation) {
            return;
        }

        $detail = [];
        foreach (array_unique(array_merge(array_keys($conflits), array_keys($absences))) as $personne) {
            $interventions = $conflits[$personne] ?? collect();
            $qui = $equipe[$personne] ?? null;
            $detail[] = [
                'utilisateur' => ['id' => $personne, 'name' => $qui?->name],
                // Lot PL2 : la personne est absente sur ce créneau. Le type du congé n'est pas dit.
                'absences' => ($absences[$personne] ?? collect())->map(fn (\App\Models\Conge $conge): array => array_diff_key(FicheConge::absence($conge), ['utilisateur' => true]))->values()->all(),
                'interventions' => $interventions->map(fn (Intervention $i): array => [
                    'id' => $i->getKey(),
                    'chantier' => $i->chantier === null ? null : ['id' => $i->chantier->getKey(), 'numero' => $i->chantier->numero, 'titre' => $i->chantier->titre],
                    'debut_le' => FichePlanning::heure($i->debut_le),
                    'fin_le' => FichePlanning::heure($i->fin_le),
                ])->values()->all(),
            ];
        }

        throw new HttpResponseException(response()->json([
            'message' => 'Conflit de planning : une personne est déjà planifiée, ou absente, sur ce créneau. Confirmez pour enregistrer quand même.',
            'motif' => 'conflit_planning',
            'conflits' => $detail,
        ], 409));
    }

    /**
     * @param Chantier $chantier
     * @return void
     *
     * @throws ValidationException
     */
    private function exigerChantierOuvert(Chantier $chantier): void
    {
        if (in_array((string) $chantier->statut, ['annule', 'clos'], true)) {
            throw ValidationException::withMessages(['chantier_id' => 'On ne planifie pas sur un chantier annulé ou clos.']);
        }
    }

    /**
     * @param Carbon $debut
     * @param Carbon $fin
     * @return void
     *
     * @throws ValidationException
     */
    private function exigerCreneau(Carbon $debut, Carbon $fin): void
    {
        if (! $fin->greaterThan($debut)) {
            throw ValidationException::withMessages(['fin_le' => 'La fin du créneau vient après son début.']);
        }
        if ($debut->copy()->addDays(self::DUREE_MAX_JOURS)->lessThan($fin)) {
            throw ValidationException::withMessages(['fin_le' => sprintf('Un créneau dure %d jours au plus.', self::DUREE_MAX_JOURS)]);
        }
    }

    /**
     * @param Intervention $intervention
     * @param string $action
     * @return void
     *
     * @throws ValidationException
     */
    private function exigerPlanifiee(Intervention $intervention, string $action): void
    {
        if ((string) $intervention->statut !== Intervention::PLANIFIEE) {
            throw ValidationException::withMessages([
                'intervention' => sprintf('Seule une intervention planifiée %s. Celle-ci est « %s ».', $action, Intervention::STATUTS[(string) $intervention->statut] ?? $intervention->statut),
            ]);
        }
    }

    /**
     * Les personnes à affecter : elles font partie de l'entreprise, sans doublon.
     *
     * @param list<int> $ids
     * @param string $entreprise
     * @param string $champ Champ auquel rattacher l'erreur.
     * @return Collection<int, User>
     *
     * @throws ValidationException
     */
    private function personnes(array $ids, string $entreprise, string $champ = 'utilisateur_ids'): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $trouvees = User::query()->where('tenant_id', $entreprise)->whereIn('id', $ids)->get()->keyBy(fn (User $u): int => (int) $u->getKey());
        foreach ($ids as $id) {
            if (! $trouvees->has($id)) {
                throw ValidationException::withMessages([$champ => 'Une des personnes choisies ne fait pas partie de l\'entreprise.']);
            }
        }

        return collect($ids)->map(fn (int $id): User => $trouvees[$id])->values();
    }

    /**
     * @param Intervention $intervention
     * @return array<string, mixed> Ce que le journal retient d'une intervention.
     */
    private function proprietes(Intervention $intervention): array
    {
        return [
            'chantier_id' => (int) $intervention->chantier_id,
            'utilisateur_id' => $intervention->utilisateur_id === null ? null : (int) $intervention->utilisateur_id,
            'debut_le' => FichePlanning::heure($intervention->debut_le),
            'fin_le' => FichePlanning::heure($intervention->fin_le),
            'statut' => (string) $intervention->statut,
        ];
    }
}
