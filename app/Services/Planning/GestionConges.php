<?php

namespace App\Services\Planning;

use App\Models\Conge;
use App\Models\Intervention;
use App\Models\Parametre;
use App\Models\User;
use App\Notifications\CongeNotification;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Les demandes de congés (tâche 3.11, lot PL2, règles du 18 décembre 2026).
 *
 *  - Tout utilisateur pose ses congés. Un valideur (`conges.valider` :
 *    Direction, Ressources Humaines) peut saisir une demande pour quelqu'un
 *    d'autre ; la demande dit toujours qui l'a saisie, et la personne est
 *    prévenue.
 *  - Personne ne valide sa propre demande. La demande d'une personne des
 *    Ressources Humaines ou de la Direction n'est décidée que par la
 *    Direction. La seule personne de la Direction est validée directement.
 *  - Deux demandes en cours de la même personne ne se chevauchent pas.
 *  - Un refus demande un motif.
 *  - Valider un congé pendant lequel la personne a des interventions
 *    demande une confirmation. Les interventions ne sont pas annulées : elles
 *    sont marquées en conflit, et quelqu'un décide.
 *  - Annuler : librement tant que la demande est en attente ; une fois
 *    validée, le demandeur demande l'annulation et un valideur décide ; un
 *    valideur peut toujours annuler un congé validé, avec un motif.
 *  - Une demi-journée se coupe à l'heure réglée par l'entreprise (midi par
 *    défaut). Chaque congé garde l'heure en vigueur le jour de sa demande :
 *    changer le réglage ne déplace aucun congé déjà posé.
 */
class GestionConges
{
    public const DUREE_MAX_JOURS = 60;

    /** Le réglage de l'entreprise : l'heure où se coupe une demi-journée de congé. */
    public const CLE_COUPURE = 'conges_heure_coupure';

    public const COUPURE_DEFAUT = '12:00';

    /**
     * L'heure de coupure d'une demi-journée, pour l'entreprise courante.
     * « Le matin seulement » libère la personne à partir de cette heure ;
     * « l'après-midi seulement » la rend absente à partir de cette heure.
     *
     * @return array{0: int, 1: int} L'heure et les minutes, à l'heure de Paris.
     */
    public static function heureCoupure(): array
    {
        $valeur = (string) (Parametre::lire(self::CLE_COUPURE) ?? self::COUPURE_DEFAUT);
        // Une valeur illisible ne doit jamais empêcher de poser un congé : midi reprend.
        if (preg_match('/^(\d{2}):(\d{2})$/', $valeur, $morceaux) !== 1 || (int) $morceaux[1] > 23 || (int) $morceaux[2] > 59) {
            preg_match('/^(\d{2}):(\d{2})$/', self::COUPURE_DEFAUT, $morceaux);
        }

        return [(int) $morceaux[1], (int) $morceaux[2]];
    }

    /**
     * @param User $utilisateur
     * @return bool Peut-il décider des demandes de congés ?
     */
    public static function estValideur(User $utilisateur): bool
    {
        return $utilisateur->can('conges.valider');
    }

    /**
     * Ce valideur peut-il décider de cette demande ?
     *
     * @param User $valideur
     * @param Conge $conge
     * @return bool
     */
    public static function peutDecider(User $valideur, Conge $conge): bool
    {
        if (! self::estValideur($valideur) || (int) $valideur->getKey() === (int) $conge->utilisateur_id) {
            return false;
        }
        $demandeur = $conge->utilisateur;

        // Les congés des Ressources Humaines et de la Direction ne se décident qu'à la Direction.
        return $demandeur === null
            || ! $demandeur->hasAnyRole(['Direction', 'Ressources Humaines'])
            || $valideur->hasRole('Direction');
    }

    /**
     * Enregistre une demande.
     *
     * @param User $personne Celui qui sera absent.
     * @param array{type: string, premier_jour: string, dernier_jour: string, debut_apres_midi?: bool, fin_matin?: bool, commentaire?: string|null} $donnees
     * @param User $auteur Celui qui saisit : la personne elle-même, ou un valideur.
     * @return Conge
     *
     * @throws ValidationException
     */
    public function demander(User $personne, array $donnees, User $auteur): Conge
    {
        $pourUnAutre = (int) $personne->getKey() !== (int) $auteur->getKey();
        $premier = Carbon::parse((string) $donnees['premier_jour'], GestionPlanning::FUSEAU)->startOfDay();
        $dernier = Carbon::parse((string) $donnees['dernier_jour'], GestionPlanning::FUSEAU)->startOfDay();
        $apresMidi = (bool) ($donnees['debut_apres_midi'] ?? false);
        $matin = (bool) ($donnees['fin_matin'] ?? false);

        if ($dernier->lessThan($premier)) {
            throw ValidationException::withMessages(['dernier_jour' => 'Le dernier jour vient le même jour ou après le premier.']);
        }
        if ($premier->equalTo($dernier) && $apresMidi && $matin) {
            throw ValidationException::withMessages(['fin_matin' => 'Sur une seule journée, choisissez le matin ou l\'après-midi, pas les deux.']);
        }
        if ($premier->toDateString() < Carbon::now(GestionPlanning::FUSEAU)->toDateString() && ! $pourUnAutre) {
            throw ValidationException::withMessages(['premier_jour' => 'On ne demande pas un congé dans le passé. Un valideur peut régulariser.']);
        }
        $jours = (int) round(Carbon::parse($premier->toDateString(), 'UTC')->diffInDays(Carbon::parse($dernier->toDateString(), 'UTC'))) + 1;
        if ($jours > self::DUREE_MAX_JOURS) {
            throw ValidationException::withMessages(['dernier_jour' => sprintf('Une demande couvre %d jours au plus.', self::DUREE_MAX_JOURS)]);
        }

        $fuseau = (string) config('app.timezone');
        // L'heure de coupure est lue maintenant, et le congé la garde (réglage de l'entreprise).
        [$heure, $minutes] = self::heureCoupure();
        $debut = ($apresMidi ? $premier->copy()->setTime($heure, $minutes) : $premier->copy())->setTimezone($fuseau);
        $fin = ($matin ? $dernier->copy()->setTime($heure, $minutes) : $dernier->copy()->addDay()->startOfDay())->setTimezone($fuseau);

        $dejaLa = Conge::query()
            ->where('utilisateur_id', $personne->getKey())
            ->whereIn('statut', Conge::ACTIVES)
            ->where('debut_le', '<', $fin)
            ->where('fin_le', '>', $debut)
            ->exists();
        if ($dejaLa) {
            throw ValidationException::withMessages(['premier_jour' => 'Une autre demande de congé couvre déjà une partie de cette période.']);
        }

        // La seule personne de la Direction n'a personne pour valider son congé.
        $directe = ! $pourUnAutre && $personne->hasRole('Direction') && $this->valideursPour($personne)->isEmpty();
        $commentaire = trim((string) ($donnees['commentaire'] ?? ''));

        $conge = DB::transaction(function () use ($personne, $auteur, $donnees, $premier, $dernier, $apresMidi, $matin, $debut, $fin, $commentaire, $directe): Conge {
            $conge = new Conge();
            $conge->forceFill([
                'utilisateur_id' => $personne->getKey(),
                'type' => (string) $donnees['type'],
                'premier_jour' => $premier->toDateString(),
                'dernier_jour' => $dernier->toDateString(),
                'debut_apres_midi' => $apresMidi,
                'fin_matin' => $matin,
                'debut_le' => $debut,
                'fin_le' => $fin,
                'commentaire' => $commentaire === '' ? null : $commentaire,
                'statut' => $directe ? Conge::VALIDEE : Conge::EN_ATTENTE,
                'saisi_par' => $auteur->getKey(),
                'decide_le' => $directe ? now() : null,
                'validation_directe' => $directe,
            ])->save();

            $this->journal($conge, 'conge_demande', $auteur, [
                'saisi_pour_un_autre' => (int) $personne->getKey() !== (int) $auteur->getKey(),
                // Validée sans valideur : la seule personne de la Direction.
                'validation_directe' => $directe,
            ], sprintf('Congé demandé pour %s.', $personne->name));

            return $conge;
        });

        $conge->setRelation('utilisateur', $personne);
        if ($pourUnAutre) {
            $personne->notify(new CongeNotification($conge, CongeNotification::SAISI_POUR_VOUS));
        }
        if (! $directe) {
            // Celui qui vient de saisir la demande n'a pas besoin d'en être prévenu.
            $aPrevenir = $this->valideursPour($personne)->reject(fn (User $u): bool => (int) $u->getKey() === (int) $auteur->getKey());
            Notification::send($aPrevenir, new CongeNotification($conge, CongeNotification::A_VALIDER));
        }

        return $conge;
    }

    /**
     * Valide une demande en attente. Si la personne a des interventions
     * pendant son congé, une confirmation est demandée (409).
     *
     * @param Conge $conge
     * @param bool $confirmation
     * @param User $valideur
     * @return Conge
     *
     * @throws ValidationException
     * @throws HttpResponseException 409 si des interventions ne sont pas confirmées.
     */
    public function valider(Conge $conge, bool $confirmation, User $valideur): Conge
    {
        $this->exigerDecideur($conge, $valideur);
        $this->exigerStatut($conge, Conge::EN_ATTENTE, 'se valide');

        $interventions = self::interventionsPendant($conge);
        if ($interventions->isNotEmpty() && ! $confirmation) {
            throw new HttpResponseException(response()->json([
                'message' => 'Cette personne a des interventions pendant ce congé. Confirmez pour valider quand même : elles resteront au planning, marquées en conflit.',
                'motif' => 'interventions_pendant_conge',
                'interventions' => FicheConge::interventions($interventions),
            ], 409));
        }

        DB::transaction(function () use ($conge, $valideur, $interventions): void {
            $conge->forceFill(['statut' => Conge::VALIDEE, 'decide_par' => $valideur->getKey(), 'decide_le' => now()])->save();
            $this->journal($conge, 'conge_valide', $valideur, [
                // Validé en connaissance de cause : ces interventions sont maintenant en conflit.
                'interventions_confirmees' => $interventions->map(fn (Intervention $i): int => (int) $i->getKey())->values()->all(),
            ], 'Congé validé.');
        });
        $conge->utilisateur?->notify(new CongeNotification($conge, CongeNotification::VALIDE));

        return $conge;
    }

    /**
     * Refuse une demande en attente. Motif obligatoire.
     *
     * @param Conge $conge
     * @param string|null $motif
     * @param User $valideur
     * @return Conge
     *
     * @throws ValidationException
     */
    public function refuser(Conge $conge, ?string $motif, User $valideur): Conge
    {
        $this->exigerDecideur($conge, $valideur);
        $this->exigerStatut($conge, Conge::EN_ATTENTE, 'se refuse');
        $motif = $this->motif($motif, 'Un motif est obligatoire pour refuser un congé.');

        DB::transaction(function () use ($conge, $valideur, $motif): void {
            $conge->forceFill(['statut' => Conge::REFUSEE, 'decide_par' => $valideur->getKey(), 'decide_le' => now(), 'refus_motif' => $motif])->save();
            $this->journal($conge, 'conge_refuse', $valideur, ['motif' => $motif], 'Congé refusé.');
        });
        $conge->utilisateur?->notify(new CongeNotification($conge, CongeNotification::REFUSE));

        return $conge;
    }

    /**
     * Annule, ou demande l'annulation.
     *
     *  - Le demandeur (ou celui qui a saisi pour lui) annule librement une demande en attente.
     *  - Pour un congé validé qui n'a pas commencé, le demandeur demande
     *    l'annulation : un valideur décidera.
     *  - Un valideur annule un congé validé, avec un motif (régularisation).
     *
     * @param Conge $conge
     * @param string|null $motif
     * @param User $auteur
     * @return Conge
     *
     * @throws ValidationException
     */
    public function annuler(Conge $conge, ?string $motif, User $auteur): Conge
    {
        $statut = (string) $conge->statut;
        $leSien = (int) $auteur->getKey() === (int) $conge->utilisateur_id;
        $decideur = self::peutDecider($auteur, $conge);

        if ($statut === Conge::EN_ATTENTE) {
            if (! $leSien && ! $decideur && (int) $conge->saisi_par !== (int) $auteur->getKey()) {
                throw ValidationException::withMessages(['conge' => 'Vous ne pouvez pas annuler cette demande.']);
            }

            return $this->clore($conge, Conge::ANNULEE, trim((string) $motif) === '' ? null : trim((string) $motif), $auteur, ! $leSien);
        }

        if ($statut !== Conge::VALIDEE) {
            throw ValidationException::withMessages(['conge' => sprintf('Cette demande est « %s » : elle ne s\'annule plus.', Conge::STATUTS[$statut] ?? $statut)]);
        }

        if ($decideur) {
            return $this->clore($conge, Conge::ANNULEE_APRES_VALIDATION, $this->motif($motif, 'Un motif est obligatoire pour annuler un congé validé.'), $auteur, true);
        }
        if (! $leSien) {
            throw ValidationException::withMessages(['conge' => 'Vous ne pouvez pas annuler ce congé.']);
        }
        if (! $conge->debut_le->greaterThan(now())) {
            throw ValidationException::withMessages(['conge' => 'Ce congé a déjà commencé : seul un valideur peut le corriger.']);
        }
        if ($conge->annulation_demandee_le !== null) {
            throw ValidationException::withMessages(['conge' => 'L\'annulation de ce congé est déjà demandée.']);
        }

        DB::transaction(function () use ($conge, $auteur): void {
            $conge->forceFill(['annulation_demandee_le' => now()])->save();
            $this->journal($conge, 'conge_annulation_demandee', $auteur, [], 'Annulation d\'un congé validé demandée.');
        });
        Notification::send($this->valideursPour($conge->utilisateur ?? $auteur), new CongeNotification($conge, CongeNotification::ANNULATION_DEMANDEE));

        return $conge;
    }

    /**
     * Un valideur répond à une demande d'annulation d'un congé validé.
     *
     * @param Conge $conge
     * @param bool $accepter
     * @param string|null $motif Obligatoire pour refuser.
     * @param User $valideur
     * @return Conge
     *
     * @throws ValidationException
     */
    public function repondreAnnulation(Conge $conge, bool $accepter, ?string $motif, User $valideur): Conge
    {
        $this->exigerDecideur($conge, $valideur);
        if ((string) $conge->statut !== Conge::VALIDEE || $conge->annulation_demandee_le === null) {
            throw ValidationException::withMessages(['conge' => 'Aucune annulation n\'est demandée pour ce congé.']);
        }

        if ($accepter) {
            return $this->clore($conge, Conge::ANNULEE_APRES_VALIDATION, trim((string) $motif) === '' ? 'Annulation demandée par le salarié.' : trim((string) $motif), $valideur, true);
        }

        $motif = $this->motif($motif, 'Un motif est obligatoire pour refuser une annulation.');
        DB::transaction(function () use ($conge, $valideur, $motif): void {
            $conge->forceFill(['annulation_demandee_le' => null])->save();
            $this->journal($conge, 'conge_annulation_refusee', $valideur, ['motif' => $motif], 'Annulation d\'un congé refusée : il reste validé.');
        });
        $conge->utilisateur?->notify(new CongeNotification($conge, CongeNotification::ANNULATION_REFUSEE));

        return $conge;
    }

    /**
     * Les interventions non annulées de la personne pendant son congé.
     *
     * @param Conge $conge
     * @return Collection<int, Intervention>
     */
    public static function interventionsPendant(Conge $conge): Collection
    {
        return Intervention::query()
            ->with('chantier')
            ->where('utilisateur_id', $conge->utilisateur_id)
            ->where('statut', '!=', Intervention::ANNULEE)
            ->where('debut_le', '<', $conge->fin_le)
            ->where('fin_le', '>', $conge->debut_le)
            ->orderBy('debut_le')
            ->get();
    }

    /**
     * Les congés validés d'une personne qui chevauchent un créneau.
     *
     * @param int $personne
     * @param Carbon $debut
     * @param Carbon $fin
     * @return Collection<int, Conge>
     */
    public static function absencesPendant(int $personne, Carbon $debut, Carbon $fin): Collection
    {
        return Conge::query()
            ->where('utilisateur_id', $personne)
            ->where('statut', Conge::VALIDEE)
            ->where('debut_le', '<', $fin)
            ->where('fin_le', '>', $debut)
            ->orderBy('debut_le')
            ->get();
    }

    /**
     * Ceux qui peuvent décider du congé de cette personne.
     *
     * @param User $personne
     * @return Collection<int, User>
     */
    public function valideursPour(User $personne): Collection
    {
        $roles = $personne->hasAnyRole(['Direction', 'Ressources Humaines']) ? ['Direction'] : ['Direction', 'Ressources Humaines'];

        return User::role($roles)
            ->where('tenant_id', $personne->tenant_id)
            ->whereKeyNot($personne->getKey())
            ->get()
            ->filter(fn (User $u): bool => self::estValideur($u))
            ->values();
    }

    /**
     * @param Conge $conge
     * @param string $statut annulee | annulee_apres_validation
     * @param string|null $motif
     * @param User $auteur
     * @param bool $prevenir Prévenir la personne (quand ce n'est pas elle qui annule).
     * @return Conge
     */
    private function clore(Conge $conge, string $statut, ?string $motif, User $auteur, bool $prevenir): Conge
    {
        DB::transaction(function () use ($conge, $statut, $motif, $auteur): void {
            $conge->forceFill([
                'statut' => $statut,
                'annulation_demandee_le' => null,
                'annulee_le' => now(),
                'annulee_par' => $auteur->getKey(),
                'annulee_motif' => $motif,
            ])->save();
            $this->journal($conge, 'conge_annule', $auteur, ['motif' => $motif], 'Congé annulé.');
        });
        if ($prevenir) {
            $conge->utilisateur?->notify(new CongeNotification($conge, CongeNotification::ANNULE));
        }

        return $conge;
    }

    /**
     * @param Conge $conge
     * @param User $valideur
     * @return void
     *
     * @throws ValidationException
     */
    private function exigerDecideur(Conge $conge, User $valideur): void
    {
        if (self::peutDecider($valideur, $conge)) {
            return;
        }
        $message = (int) $valideur->getKey() === (int) $conge->utilisateur_id
            ? 'Personne ne décide de sa propre demande de congé.'
            : 'Le congé d\'une personne de la Direction ou des Ressources Humaines ne se décide qu\'à la Direction.';

        throw ValidationException::withMessages(['conge' => $message]);
    }

    /**
     * @param Conge $conge
     * @param string $attendu
     * @param string $action
     * @return void
     *
     * @throws ValidationException
     */
    private function exigerStatut(Conge $conge, string $attendu, string $action): void
    {
        if ((string) $conge->statut !== $attendu) {
            throw ValidationException::withMessages([
                'conge' => sprintf('Seule une demande « %s » %s. Celle-ci est « %s ».', Conge::STATUTS[$attendu], $action, Conge::STATUTS[(string) $conge->statut] ?? $conge->statut),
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
     * @param Conge $conge
     * @param string $evenement
     * @param User $auteur
     * @param array<string, mixed> $plus
     * @param string $phrase
     * @return void
     */
    private function journal(Conge $conge, string $evenement, User $auteur, array $plus, string $phrase): void
    {
        activity()
            ->performedOn($conge)
            ->causedBy($auteur)
            ->event($evenement)
            ->withProperties([
                'utilisateur_id' => (int) $conge->utilisateur_id,
                'type' => (string) $conge->type,
                'premier_jour' => $conge->premier_jour->toDateString(),
                'dernier_jour' => $conge->dernier_jour->toDateString(),
                'debut_apres_midi' => (bool) $conge->debut_apres_midi,
                'fin_matin' => (bool) $conge->fin_matin,
                'statut' => (string) $conge->statut,
                // Le commentaire n'est pas recopié au journal : il dit seulement qu'il existe.
                'commentaire' => $conge->commentaire !== null,
            ] + $plus)
            ->log($phrase);
    }
}
