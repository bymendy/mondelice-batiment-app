<?php

namespace App\Services\Pointages;

use App\Models\Chantier;
use App\Models\Intervention;
use App\Models\Pointage;
use App\Models\User;
use App\Services\Planning\GestionConges;
use App\Services\Planning\GestionPlanning;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Les pointages d'heures (tâche 3.12, règles du 18 décembre 2026).
 *
 *  - Un pointage = une personne, un chantier, un jour, des heures : début,
 *    fin et pause ; la durée est calculée.
 *  - Celui qui pointe sans pouvoir corriger (le Salarié terrain) pointe pour
 *    lui-même, depuis une de ses interventions, pour aujourd'hui ou les
 *    7 derniers jours. Ceux qui corrigent (Ressources Humaines, Direction)
 *    pointent pour n'importe qui, sur n'importe quel chantier, sans délai.
 *  - On ne pointe pas dans le futur. 16 heures au plus par pointage. Deux
 *    pointages de la même personne ne se chevauchent pas.
 *  - Plus de 10 heures dans la journée, ou un pointage pendant un congé
 *    validé : accepté, mais signalé.
 *  - Un pointage n'est jamais modifié ni effacé : il est corrigé par un
 *    nouveau pointage, ou annulé. L'ancien reste visible.
 *  - « Modifier » (permission de la matrice) veut dire corriger ;
 *    « supprimer » veut dire annuler avec un motif.
 */
class GestionPointages
{
    /** Délai, en jours, pour pointer en retard sans passer par une régularisation. */
    public const RETARD_MAX_JOURS = 7;

    public const DUREE_MAX_MINUTES = 960;

    /** Au-delà, dans la journée, le pointage est signalé. */
    public const JOURNEE_SIGNALEE_MINUTES = 600;

    /** Un chantier dans un de ces statuts ne reçoit pas de pointage. */
    public const CHANTIERS_FERMES = ['cree', 'annule'];

    /**
     * @param User $utilisateur
     * @return bool Peut-il corriger un pointage, et pointer pour quelqu'un d'autre ?
     */
    public static function peutCorriger(User $utilisateur): bool
    {
        return $utilisateur->can('pointages.corriger') || $utilisateur->can('pointages.modifier');
    }

    /**
     * @param User $utilisateur
     * @return bool Peut-il annuler le pointage de n'importe qui (avec un motif) ?
     */
    public static function peutAnnulerPourTous(User $utilisateur): bool
    {
        return $utilisateur->can('pointages.corriger') || $utilisateur->can('pointages.supprimer');
    }

    /**
     * Ce que le lecteur voit. La règle ne dépend pas du nom du rôle :
     *  - `tout` : il corrige (Ressources Humaines, Direction) ;
     *  - `le_sien` : il pointe sans corriger (Salarié terrain) ;
     *  - `equipe` : il voit sans pointer (Conducteur de travaux) : les
     *    pointages des chantiers dont il est responsable.
     *
     * @param User $lecteur
     * @return string
     */
    public static function perimetre(User $lecteur): string
    {
        if (self::peutCorriger($lecteur)) {
            return 'tout';
        }

        return $lecteur->can('pointages.creer') ? 'le_sien' : 'equipe';
    }

    /**
     * Les pointages que le lecteur a le droit de voir.
     *
     * @param User $lecteur
     * @return Builder<Pointage>
     */
    public static function visibles(User $lecteur): Builder
    {
        $requete = Pointage::query();

        return match (self::perimetre($lecteur)) {
            'tout' => $requete,
            'le_sien' => $requete->where('utilisateur_id', $lecteur->getKey()),
            default => $requete->whereIn('chantier_id', Chantier::query()->where('responsable_id', $lecteur->getKey())->select('id')),
        };
    }

    /**
     * Enregistre un pointage.
     *
     * @param User $personne Celui qui a travaillé.
     * @param array{jour: string, debut: string, fin: string, pause_minutes?: int|null, note?: string|null, chantier_id?: int|null, intervention_id?: int|null} $donnees
     * @param User $auteur Celui qui saisit.
     * @return Pointage
     *
     * @throws ValidationException
     */
    public function pointer(User $personne, array $donnees, User $auteur): Pointage
    {
        return DB::transaction(function () use ($personne, $donnees, $auteur): Pointage {
            $pointage = $this->enregistrer($personne, $donnees, $auteur, null);
            $this->journal($pointage, 'pointage_cree', $auteur, [
                'saisi_pour_un_autre' => (int) $personne->getKey() !== (int) $auteur->getKey(),
            ], sprintf('Pointage enregistré pour %s.', $personne->name));

            return $pointage;
        });
    }

    /**
     * Corrige un pointage : un nouveau pointage le remplace. L'ancien reste,
     * marqué « corrigé », avec le motif et l'auteur.
     *
     * @param Pointage $ancien
     * @param array<string, mixed> $donnees Seulement ce qui change : jour, debut, fin, pause_minutes, note, chantier_id, intervention_id.
     * @param string|null $motif Obligatoire.
     * @param User $auteur
     * @return Pointage Le nouveau pointage.
     *
     * @throws ValidationException
     */
    public function corriger(Pointage $ancien, array $donnees, ?string $motif, User $auteur): Pointage
    {
        $this->exigerActif($ancien, 'se corrige');
        $motif = $this->motif($motif, 'Un motif est obligatoire pour corriger un pointage.');
        $personne = $ancien->utilisateur;
        if ($personne === null) {
            throw ValidationException::withMessages(['pointage' => 'La personne de ce pointage n\'existe plus.']);
        }

        // Ce qui n'est pas redonné est repris de l'ancien pointage.
        $complet = [
            'jour' => (string) ($donnees['jour'] ?? $ancien->jour->toDateString()),
            'debut' => (string) ($donnees['debut'] ?? $ancien->debut_le->copy()->setTimezone(GestionPlanning::FUSEAU)->format('H:i')),
            'fin' => (string) ($donnees['fin'] ?? $ancien->fin_le->copy()->setTimezone(GestionPlanning::FUSEAU)->format('H:i')),
            'pause_minutes' => (int) ($donnees['pause_minutes'] ?? $ancien->pause_minutes),
            'note' => array_key_exists('note', $donnees) ? $donnees['note'] : $ancien->note,
        ];
        if (($donnees['intervention_id'] ?? null) !== null) {
            $complet['intervention_id'] = (int) $donnees['intervention_id'];
            $complet['chantier_id'] = ($donnees['chantier_id'] ?? null) === null ? null : (int) $donnees['chantier_id'];
        } elseif (($donnees['chantier_id'] ?? null) !== null && (int) $donnees['chantier_id'] !== (int) $ancien->chantier_id) {
            // Un autre chantier : le lien avec l'ancienne intervention ne tient plus.
            $complet['chantier_id'] = (int) $donnees['chantier_id'];
            $complet['intervention_id'] = null;
        } else {
            $complet['chantier_id'] = (int) $ancien->chantier_id;
            $complet['intervention_id'] = $ancien->intervention_id === null ? null : (int) $ancien->intervention_id;
        }

        return DB::transaction(function () use ($ancien, $personne, $complet, $motif, $auteur): Pointage {
            $nouveau = $this->enregistrer($personne, $complet, $auteur, $ancien);
            $avant = $this->proprietes($ancien);
            $ancien->forceFill([
                'statut' => Pointage::CORRIGE,
                'remplace_par_id' => $nouveau->getKey(),
                'clos_le' => now(),
                'clos_par' => $auteur->getKey(),
                'clos_motif' => $motif,
            ])->save();

            $this->journal($ancien, 'pointage_corrige', $auteur, [
                'motif' => $motif,
                'avant' => $avant,
                'apres' => $this->proprietes($nouveau),
                'remplace_par_id' => (int) $nouveau->getKey(),
            ], 'Pointage corrigé : un nouveau pointage le remplace.');

            return $nouveau;
        });
    }

    /**
     * Annule un pointage. Il reste visible, marqué « annulé ».
     *
     *  - Ceux qui annulent pour tous (Ressources Humaines, Direction) : motif obligatoire.
     *  - La personne elle-même : seulement un pointage qu'elle a saisi, et le
     *    jour de la saisie. Le motif est facultatif.
     *
     * @param Pointage $pointage
     * @param string|null $motif
     * @param User $auteur
     * @return Pointage
     *
     * @throws ValidationException
     */
    public function annuler(Pointage $pointage, ?string $motif, User $auteur): Pointage
    {
        $this->exigerActif($pointage, 's\'annule');

        if (self::peutAnnulerPourTous($auteur)) {
            $motif = $this->motif($motif, 'Un motif est obligatoire pour annuler un pointage.');
        } else {
            abort_unless(self::annulableParSonAuteur($pointage, $auteur) !== null, 403, 'Vous ne pouvez pas annuler ce pointage.');
            if (! self::annulableParSonAuteur($pointage, $auteur)) {
                throw ValidationException::withMessages(['pointage' => 'Vous n\'annulez que les pointages que vous avez saisis, le jour de la saisie. Ensuite, demandez une correction aux Ressources Humaines.']);
            }
            $motif = trim((string) $motif) === '' ? null : trim((string) $motif);
        }

        DB::transaction(function () use ($pointage, $motif, $auteur): void {
            $pointage->forceFill([
                'statut' => Pointage::ANNULE,
                'clos_le' => now(),
                'clos_par' => $auteur->getKey(),
                'clos_motif' => $motif,
            ])->save();
            $this->journal($pointage, 'pointage_annule', $auteur, ['motif' => $motif], 'Pointage annulé.');
        });

        return $pointage;
    }

    /**
     * La personne peut-elle annuler elle-même ce pointage ?
     *
     * @param Pointage $pointage
     * @param User $auteur
     * @return bool|null null : ce n'est pas son pointage ; false : c'est le sien, mais plus annulable par elle ; true : oui.
     */
    public static function annulableParSonAuteur(Pointage $pointage, User $auteur): ?bool
    {
        if ((int) $pointage->utilisateur_id !== (int) $auteur->getKey() || ! $auteur->can('pointages.creer')) {
            return null;
        }
        $saisiParLui = (int) $pointage->saisi_par === (int) $auteur->getKey();
        $saisiAujourdhui = $pointage->created_at !== null
            && $pointage->created_at->copy()->setTimezone(GestionPlanning::FUSEAU)->toDateString() === Carbon::now(GestionPlanning::FUSEAU)->toDateString();

        return $saisiParLui && $saisiAujourdhui;
    }

    /**
     * Contrôle et écrit un pointage. Appelé dans une transaction.
     *
     * @param User $personne
     * @param array<string, mixed> $donnees
     * @param User $auteur
     * @param Pointage|null $remplace Le pointage que celui-ci corrige : il ne compte plus.
     * @return Pointage
     *
     * @throws ValidationException
     */
    private function enregistrer(User $personne, array $donnees, User $auteur, ?Pointage $remplace): Pointage
    {
        $libre = self::peutCorriger($auteur);
        $paris = GestionPlanning::FUSEAU;
        $jour = Carbon::parse((string) $donnees['jour'], $paris)->startOfDay();
        $aujourdhui = Carbon::now($paris)->startOfDay();

        if ($jour->greaterThan($aujourdhui)) {
            throw ValidationException::withMessages(['jour' => 'On ne pointe pas dans le futur.']);
        }
        $retard = (int) round(Carbon::parse($jour->toDateString(), 'UTC')->diffInDays(Carbon::parse($aujourdhui->toDateString(), 'UTC')));
        if (! $libre && $retard > self::RETARD_MAX_JOURS) {
            throw ValidationException::withMessages(['jour' => sprintf('Vous pointez pour aujourd\'hui ou les %d derniers jours. Au-delà, demandez une régularisation aux Ressources Humaines.', self::RETARD_MAX_JOURS)]);
        }

        // Le chantier : celui de l'intervention, ou celui qui est donné (régularisation).
        $intervention = null;
        $chantierId = ($donnees['chantier_id'] ?? null) === null ? null : (int) $donnees['chantier_id'];
        if (($donnees['intervention_id'] ?? null) !== null) {
            $intervention = Intervention::query()->find((int) $donnees['intervention_id']);
            if ($intervention === null || (int) $intervention->utilisateur_id !== (int) $personne->getKey()) {
                throw ValidationException::withMessages(['intervention_id' => 'Cette intervention n\'est pas celle de la personne qui pointe.']);
            }
            if ((string) $intervention->statut === Intervention::ANNULEE) {
                throw ValidationException::withMessages(['intervention_id' => 'Cette intervention est annulée : on n\'y pointe pas.']);
            }
            $premier = $intervention->debut_le->copy()->setTimezone($paris)->toDateString();
            $dernier = $intervention->fin_le->copy()->setTimezone($paris)->toDateString();
            if ($jour->toDateString() < $premier || $jour->toDateString() > $dernier) {
                throw ValidationException::withMessages(['jour' => 'Ce jour n\'est pas un jour de cette intervention.']);
            }
            if ($chantierId !== null && $chantierId !== (int) $intervention->chantier_id) {
                throw ValidationException::withMessages(['chantier_id' => 'Ce chantier n\'est pas celui de l\'intervention.']);
            }
            $chantierId = (int) $intervention->chantier_id;
        } elseif (! $libre) {
            throw ValidationException::withMessages(['intervention_id' => 'Choisissez une de vos interventions pour pointer.']);
        } elseif ($chantierId === null) {
            throw ValidationException::withMessages(['chantier_id' => 'Le chantier, ou une intervention, est obligatoire.']);
        }

        $chantier = Chantier::query()->find($chantierId);
        if ($chantier === null) {
            throw ValidationException::withMessages(['chantier_id' => 'Ce chantier n\'existe pas.']);
        }
        if (in_array((string) $chantier->statut, self::CHANTIERS_FERMES, true)) {
            throw ValidationException::withMessages(['chantier_id' => 'On ne pointe pas sur un chantier annulé, ni sur un chantier encore « Créé ».']);
        }

        // Les heures : début, fin et pause ; la durée est calculée.
        [$heureDebut, $minuteDebut] = array_map('intval', explode(':', (string) $donnees['debut']));
        [$heureFin, $minuteFin] = array_map('intval', explode(':', (string) $donnees['fin']));
        $fuseau = (string) config('app.timezone');
        $debut = $jour->copy()->setTime($heureDebut, $minuteDebut)->setTimezone($fuseau);
        $fin = $jour->copy()->setTime($heureFin, $minuteFin)->setTimezone($fuseau);
        if (! $fin->greaterThan($debut)) {
            throw ValidationException::withMessages(['fin' => 'L\'heure de fin vient après l\'heure de début.']);
        }
        if ($fin->greaterThan(now())) {
            throw ValidationException::withMessages(['fin' => 'On ne pointe pas dans le futur : l\'heure de fin n\'est pas encore passée.']);
        }
        $brut = intdiv($fin->getTimestamp() - $debut->getTimestamp(), 60);
        $pause = (int) ($donnees['pause_minutes'] ?? 0);
        if ($pause < 0 || $pause >= $brut) {
            throw ValidationException::withMessages(['pause_minutes' => 'La pause est plus courte que le temps entre le début et la fin.']);
        }
        $duree = $brut - $pause;
        if ($duree > self::DUREE_MAX_MINUTES) {
            throw ValidationException::withMessages(['fin' => 'Un pointage couvre 16 heures de travail au plus.']);
        }

        // Une seule écriture à la fois pour une même personne : pas de chevauchement.
        User::query()->whereKey($personne->getKey())->lockForUpdate()->first();
        $autres = Pointage::query()
            ->where('utilisateur_id', $personne->getKey())
            ->where('statut', Pointage::ACTIF)
            ->when($remplace !== null, fn (Builder $q) => $q->where('id', '!=', $remplace->getKey()));
        if ((clone $autres)->where('debut_le', '<', $fin)->where('fin_le', '>', $debut)->exists()) {
            throw ValidationException::withMessages(['debut' => 'Cette personne a déjà un pointage sur ces heures.']);
        }
        $dejaCeJour = (int) (clone $autres)->where('jour', $jour->toDateString())->sum('duree_minutes');

        $note = trim((string) ($donnees['note'] ?? ''));
        $pointage = new Pointage();
        $pointage->forceFill([
            'utilisateur_id' => $personne->getKey(),
            'chantier_id' => $chantierId,
            'intervention_id' => $intervention?->getKey(),
            'statut' => Pointage::ACTIF,
            'jour' => $jour->toDateString(),
            'debut_le' => $debut,
            'fin_le' => $fin,
            'pause_minutes' => $pause,
            'duree_minutes' => $duree,
            'note' => $note === '' ? null : $note,
            'saisi_par' => $auteur->getKey(),
            'signale_longue_journee' => $dejaCeJour + $duree > self::JOURNEE_SIGNALEE_MINUTES,
            'pendant_conge' => GestionConges::absencesPendant((int) $personne->getKey(), $debut, $fin)->isNotEmpty(),
        ])->save();

        return $pointage;
    }

    /**
     * @param Pointage $pointage
     * @param string $action
     * @return void
     *
     * @throws ValidationException
     */
    private function exigerActif(Pointage $pointage, string $action): void
    {
        if ((string) $pointage->statut !== Pointage::ACTIF) {
            throw ValidationException::withMessages([
                'pointage' => sprintf('Seul un pointage actif %s. Celui-ci est « %s ».', $action, Pointage::STATUTS[(string) $pointage->statut] ?? $pointage->statut),
            ]);
        }
    }

    /**
     * @param string|null $motif
     * @param string $message
     * @return string
     *
     * @throws ValidationException
     */
    private function motif(?string $motif, string $message): string
    {
        $motif = trim((string) $motif);
        if ($motif === '') {
            throw ValidationException::withMessages(['motif' => $message]);
        }

        return $motif;
    }

    /**
     * @param Pointage $pointage
     * @return array<string, mixed>
     */
    private function proprietes(Pointage $pointage): array
    {
        return [
            'utilisateur_id' => (int) $pointage->utilisateur_id,
            'chantier_id' => (int) $pointage->chantier_id,
            'intervention_id' => $pointage->intervention_id === null ? null : (int) $pointage->intervention_id,
            'jour' => Carbon::parse($pointage->jour)->toDateString(),
            'debut' => Carbon::parse($pointage->debut_le)->setTimezone(GestionPlanning::FUSEAU)->format('H:i'),
            'fin' => Carbon::parse($pointage->fin_le)->setTimezone(GestionPlanning::FUSEAU)->format('H:i'),
            'pause_minutes' => (int) $pointage->pause_minutes,
            'duree_minutes' => (int) $pointage->duree_minutes,
            // La note n'est pas recopiée au journal : il dit seulement qu'elle existe.
            'note' => $pointage->note !== null,
        ];
    }

    /**
     * @param Pointage $pointage
     * @param string $evenement
     * @param User $auteur
     * @param array<string, mixed> $plus
     * @param string $phrase
     * @return void
     */
    private function journal(Pointage $pointage, string $evenement, User $auteur, array $plus, string $phrase): void
    {
        activity()
            ->performedOn($pointage)
            ->causedBy($auteur)
            ->event($evenement)
            ->withProperties($this->proprietes($pointage) + [
                'statut' => (string) $pointage->statut,
                'signale_longue_journee' => (bool) $pointage->signale_longue_journee,
                'pendant_conge' => (bool) $pointage->pendant_conge,
            ] + $plus)
            ->log($phrase);
    }
}
