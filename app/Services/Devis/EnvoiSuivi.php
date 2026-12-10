<?php

namespace App\Services\Devis;

use App\Mail\DevisEnvoye;
use App\Models\Devis;
use App\Models\DocumentEvenement;
use App\Models\EnvoiDocument;
use App\Models\User;
use App\Notifications\DevisConsulte;
use App\Services\Entreprise\ProfilEntreprise;
use App\Services\Pdf\ArchiveDevis;
use App\Support\FormatDocument;
use App\Support\OrigineAction;
use App\Support\VisiteurPublic;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Envoi suivi d'un devis (tâche 3.7, lot B1, règles du 10 décembre 2026).
 *
 *  - Chaque envoi crée un lien personnel : un jeton aléatoire, donné une seule
 *    fois (dans la réponse de l'envoi et dans l'e-mail). La base ne garde que
 *    son empreinte : on ne peut pas retrouver un lien en lisant la base.
 *  - L'e-mail est facultatif. Il porte le lien seul, sans pièce jointe et
 *    sans pixel de suivi. Un e-mail en échec n'annule pas l'envoi.
 *  - Ouvrir la page ne compte pas : les messageries ouvrent les liens toutes
 *    seules. Seul le clic sur « Télécharger » est une consultation.
 *  - À la première consultation réelle d'un envoi, le devis passe à
 *    « Consulté » (s'il est encore « Envoyé » ou « Délivré ») et son auteur
 *    est prévenu. Une visite de robot, ou un clic quelques secondes après
 *    l'envoi, est notée « suspecte » et ne déclenche rien.
 *  - Le lien finit avec la validité du devis. Un renvoi crée un nouveau lien
 *    et annule les anciens ; le document figé reste le même.
 */
class EnvoiSuivi
{
    public const LONGUEUR_JETON = 48;

    /** En dessous de ce délai après l'envoi, un téléchargement est jugé automatique. */
    public const DELAI_ROBOT_SECONDES = 10;

    /** Sans date de validité sur le devis, le lien dure ce nombre de jours. */
    public const DUREE_SANS_VALIDITE_JOURS = 60;

    public const REGLE_CONSULTATION = 'devis_consulte';

    /** Statuts où le client peut encore lire son devis. */
    public const STATUTS_LISIBLES = ['envoye', 'delivre', 'consulte', 'relance_1', 'relance_2', 'negociation', 'accepte'];

    /**
     * Adresse du destinataire et choix d'envoyer ou non un e-mail.
     *
     * Sans adresse saisie : celle de la fiche du client, sinon celle de son
     * contact principal. Sans choix : l'e-mail part s'il y a une adresse.
     *
     * @param Devis $devis
     * @param array{par_email?: mixed, destinataire_email?: string|null} $donnees Données déjà validées.
     * @return array{0: string|null, 1: bool} L'adresse, et vrai si un e-mail doit partir.
     *
     * @throws ValidationException Si un e-mail est demandé sans aucune adresse.
     */
    public static function destinataire(Devis $devis, array $donnees): array
    {
        $saisie = trim((string) ($donnees['destinataire_email'] ?? ''));
        $adresse = $saisie !== '' ? $saisie : self::adresseDuClient($devis);
        $parEmail = array_key_exists('par_email', $donnees)
            ? filter_var($donnees['par_email'], FILTER_VALIDATE_BOOLEAN)
            : $adresse !== null;

        if ($parEmail && $adresse === null) {
            throw ValidationException::withMessages([
                'destinataire_email' => 'Le client n\'a pas d\'adresse e-mail. Indiquez une adresse, ou envoyez le devis sans e-mail.',
            ]);
        }

        return [$adresse, $parEmail];
    }

    /**
     * @param Devis $devis
     * @return string|null L'adresse de la fiche du client, sinon celle de son contact principal.
     */
    private static function adresseDuClient(Devis $devis): ?string
    {
        $client = $devis->client()->first();
        if ($client === null) {
            return null;
        }

        $principal = $client->contacts()->wherePivot('principal', true)->first();
        foreach ([$client->email, $principal?->email] as $adresse) {
            $adresse = trim((string) $adresse);
            if ($adresse !== '' && filter_var($adresse, FILTER_VALIDATE_EMAIL) !== false) {
                return $adresse;
            }
        }

        return null;
    }

    /**
     * Crée le lien personnel d'un envoi. À appeler dans la transaction de l'envoi.
     *
     * @param EnvoiDocument $envoi
     * @param Devis $devis
     * @param string|null $destinataire Adresse gardée avec l'envoi (vide si aucun e-mail ne part).
     * @return string Le jeton, à ne donner qu'une fois : il n'est pas enregistré.
     */
    public function ouvrir(EnvoiDocument $envoi, Devis $devis, ?string $destinataire): string
    {
        $jeton = Str::random(self::LONGUEUR_JETON);

        $envoi->forceFill([
            'jeton_hash' => hash('sha256', $jeton),
            'expire_le' => self::expiration($devis),
            'destinataire_email' => $destinataire,
        ])->save();
        self::noter($envoi, 'lien_cree');

        return $jeton;
    }

    /**
     * Envoie l'e-mail s'il est demandé, et décrit le lien. Un e-mail en échec
     * est noté ; il n'annule rien.
     *
     * @param EnvoiDocument $envoi
     * @param Devis $devis
     * @param string $jeton
     * @param bool $parEmail
     * @param User|null $auteur
     * @return array{lien: string, expire_le: string|null, destinataire_email: string|null, email_demande: bool, email_envoye: bool}
     */
    public function expedier(EnvoiDocument $envoi, Devis $devis, string $jeton, bool $parEmail, ?User $auteur): array
    {
        $lien = self::lien($jeton);
        $envoye = false;

        if ($parEmail && $envoi->destinataire_email !== null) {
            try {
                Mail::to($envoi->destinataire_email)->send(self::message($devis, $lien, $envoi->expire_le, $auteur));
                $envoi->forceFill(['email_envoye_le' => now()])->save();
                self::noter($envoi, 'email_envoye');
                $envoye = true;
            } catch (Throwable $erreur) {
                report($erreur);
                self::noter($envoi, 'email_echec');
            }
        }

        return [
            'lien' => $lien,
            'expire_le' => $envoi->expire_le?->toIso8601String(),
            'destinataire_email' => $envoi->destinataire_email,
            'email_demande' => $parEmail,
            'email_envoye' => $envoye,
        ];
    }

    /**
     * Renvoie le devis : nouveau lien, les anciens sont annulés. Le document
     * figé reste le même fichier.
     *
     * @param Devis $devis
     * @param string|null $destinataire
     * @param bool $parEmail
     * @param User|null $auteur
     * @return array{lien: string, expire_le: string|null, destinataire_email: string|null, email_demande: bool, email_envoye: bool}
     *
     * @throws ValidationException Si le devis n'a pas de document figé, ou si sa validité est dépassée.
     */
    public function renvoyer(Devis $devis, ?string $destinataire, bool $parEmail, ?User $auteur): array
    {
        $dernier = ArchiveDevis::dernier($devis);
        if ($dernier === null) {
            throw ValidationException::withMessages([
                'devis' => 'Ce devis n\'a pas de document figé : il a été envoyé avant la mise en place de l\'envoi suivi.',
            ]);
        }
        if (self::expiration($devis)->isPast()) {
            throw ValidationException::withMessages([
                'devis' => 'La validité de ce devis est dépassée : le lien serait refusé. Créez une nouvelle version du devis.',
            ]);
        }

        [$envoi, $jeton] = DB::transaction(function () use ($devis, $dernier, $destinataire, $parEmail, $auteur): array {
            $actifs = EnvoiDocument::query()
                ->where('devis_id', $devis->getKey())
                ->whereNotNull('jeton_hash')
                ->whereNull('revoque_le')
                ->orderBy('id')
                ->get();
            foreach ($actifs as $ancien) {
                $ancien->forceFill(['revoque_le' => now()])->save();
                self::noter($ancien, 'lien_annule');
            }

            $envoi = new EnvoiDocument();
            $envoi->forceFill([
                'devis_id' => $devis->getKey(),
                'type' => $dernier->type,
                'chemin' => $dernier->chemin,
                'nom_fichier' => $dernier->nom_fichier,
                'empreinte' => $dernier->empreinte,
                'taille' => $dernier->taille,
                'cgv_version' => $dernier->cgv_version,
                'cgv_validee' => $dernier->cgv_validee,
                'avertissements' => $dernier->avertissements,
                'envoye_par' => $auteur?->getKey(),
            ])->save();
            $jeton = $this->ouvrir($envoi, $devis, $parEmail ? $destinataire : null);

            activity()
                ->performedOn($devis)
                ->causedBy($auteur)
                ->event('lien_renvoye')
                ->withProperties(['envoi_id' => $envoi->getKey(), 'par_email' => $parEmail, 'liens_annules' => $actifs->count()])
                ->log(sprintf('Devis %s : nouveau lien envoyé au client, les anciens sont annulés.', $devis->numero));

            return [$envoi, $jeton];
        });

        return $this->expedier($envoi, $devis, $jeton, $parEmail, $auteur);
    }

    /**
     * @param string $jeton
     * @return string L'adresse de la page du client.
     */
    public static function lien(string $jeton): string
    {
        return route('document.public', ['jeton' => $jeton]);
    }

    /**
     * Retrouve un envoi par son jeton, toutes entreprises confondues : la
     * page du client n'a pas d'utilisateur connecté. L'appelant initialise
     * ensuite l'entreprise de l'envoi.
     *
     * @param string $jeton
     * @return EnvoiDocument|null
     */
    public static function trouver(string $jeton): ?EnvoiDocument
    {
        return EnvoiDocument::sansFiltreTenant()->where('jeton_hash', hash('sha256', $jeton))->first();
    }

    /**
     * @param EnvoiDocument $envoi
     * @param Devis|null $devis
     * @return string valide, annule, expire ou indisponible.
     */
    public static function etat(EnvoiDocument $envoi, ?Devis $devis): string
    {
        return match (true) {
            $envoi->revoque_le !== null => 'annule',
            $envoi->expire_le !== null && $envoi->expire_le->isPast() => 'expire',
            $devis === null || ! in_array((string) $devis->statut, self::STATUTS_LISIBLES, true) => 'indisponible',
            default => 'valide',
        };
    }

    /**
     * Enregistre un événement de l'envoi.
     *
     * @param EnvoiDocument $envoi
     * @param string $type Un des DocumentEvenement::TYPES.
     * @param Request|null $request La visite du client, s'il y en a une.
     * @param bool $suspect Visite probable d'un robot.
     * @return DocumentEvenement
     */
    public static function noter(EnvoiDocument $envoi, string $type, ?Request $request = null, bool $suspect = false): DocumentEvenement
    {
        $evenement = new DocumentEvenement();
        $evenement->forceFill([
            'tenant_id' => $envoi->tenant_id,
            'envoi_id' => $envoi->getKey(),
            'type' => $type,
            'survenu_le' => now(),
            'suspect_robot' => $suspect,
            'ip_reduite' => $request === null ? null : VisiteurPublic::ipReduite($request->ip()),
            'agent_resume' => $request === null ? null : VisiteurPublic::agent($request->userAgent()),
        ])->save();

        return $evenement;
    }

    /**
     * Le client télécharge son document. La première consultation réelle
     * d'un envoi fait passer le devis à « Consulté » et prévient son auteur.
     *
     * @param EnvoiDocument $envoi
     * @param Devis $devis
     * @param Request $request
     * @return bool Vrai si ce téléchargement est la première consultation réelle.
     */
    public function consultation(EnvoiDocument $envoi, Devis $devis, Request $request): bool
    {
        $suspect = VisiteurPublic::robot($request) || self::tropTot($envoi);
        self::noter($envoi, 'telecharge', $request, $suspect);
        if ($suspect) {
            return false;
        }

        // Une seule requête gagne, même si le client clique deux fois de suite.
        $premiere = EnvoiDocument::query()
            ->whereKey($envoi->getKey())
            ->whereNull('premiere_consultation_le')
            ->update(['premiere_consultation_le' => now()]) === 1;
        if (! $premiere) {
            return false;
        }

        $client = (string) $devis->client()->first()?->nomAffiche();
        $instant = now()->setTimezone(AutomatisationsDevis::fuseau());
        $moment = $instant->format('d/m/Y') . ' à ' . $instant->format('H:i:s');

        try {
            OrigineAction::systeme(self::REGLE_CONSULTATION, function () use ($devis, $envoi, $client): void {
                if (in_array((string) $devis->statut, ['envoye', 'delivre'], true)) {
                    app(ChangementStatutDevis::class)->appliquer($devis, 'consulte', null, ['motif' => 'Document téléchargé par le client.']);
                }
                activity()
                    ->performedOn($devis)
                    ->event('devis_consulte')
                    ->withProperties(['envoi_id' => $envoi->getKey(), 'client' => $client])
                    ->log(sprintf('Devis %s : document téléchargé par le client.', $devis->numero));
            });
        } catch (Throwable $erreur) {
            // Le client reçoit son document même si le suivi échoue.
            report($erreur);
        }

        try {
            $auteur = $devis->auteur()->first();
            if ($auteur !== null && AccesDevis::peutVoir($auteur, $devis)) {
                $auteur->notify(new DevisConsulte($devis, $client, $moment));
            }
        } catch (Throwable $erreur) {
            report($erreur);
        }

        return true;
    }

    /**
     * Les envois d'un devis et leurs événements, du plus récent au plus ancien.
     *
     * @param Devis $devis
     * @return list<array<string, mixed>>
     */
    public static function chronologie(Devis $devis): array
    {
        return EnvoiDocument::query()
            ->where('devis_id', $devis->getKey())
            ->with('evenements')
            ->orderByDesc('id')
            ->get()
            ->map(fn (EnvoiDocument $envoi): array => [
                'id' => $envoi->getKey(),
                'envoye_le' => $envoi->created_at?->toIso8601String(),
                'envoye_par' => $envoi->envoye_par,
                'empreinte' => $envoi->empreinte,
                'lien' => $envoi->jeton_hash === null ? 'aucun' : self::etat($envoi, $devis),
                'expire_le' => $envoi->expire_le?->toIso8601String(),
                'annule_le' => $envoi->revoque_le?->toIso8601String(),
                'destinataire_email' => $envoi->destinataire_email,
                'email_envoye_le' => $envoi->email_envoye_le?->toIso8601String(),
                'premiere_consultation_le' => $envoi->premiere_consultation_le?->toIso8601String(),
                'evenements' => $envoi->evenements->map(fn (DocumentEvenement $evenement): array => [
                    'type' => $evenement->type,
                    'survenu_le' => $evenement->survenu_le?->toIso8601String(),
                    'suspect_robot' => $evenement->suspect_robot,
                    'agent' => $evenement->agent_resume,
                ])->all(),
            ])
            ->all();
    }

    /**
     * Ce que l'e-mail et la page du client affichent d'un devis.
     *
     * @param Devis $devis
     * @return array<string, mixed>
     */
    public static function presentation(Devis $devis): array
    {
        $entreprise = ProfilEntreprise::entreprise();
        $format = FormatDocument::pour($entreprise);
        // Une langue sans fichier de traduction retombe sur le français.
        $langue = (string) ($entreprise->langue ?: 'fr');
        $langue = trans()->has('envoi.bonjour', $langue, false) ? $langue : 'fr';
        $type = $devis->devis_parent_id === null ? 'devis' : 'avenant';
        $nom = trim((string) $entreprise->raison_sociale) !== '' ? trim((string) $entreprise->raison_sociale) : (string) config('app.name');

        return [
            'langue' => $langue,
            't' => (array) trans('envoi', [], $langue),
            'type' => $type,
            'entreprise' => $nom,
            'entreprise_email' => trim((string) $entreprise->email) !== '' ? trim((string) $entreprise->email) : null,
            'entreprise_telephone' => trim((string) $entreprise->telephone) !== '' ? trim((string) $entreprise->telephone) : null,
            'numero' => (string) $devis->numero,
            'objet' => trim((string) $devis->titre),
            'date' => $format->date($devis->date_devis),
            'validite' => $format->date($devis->date_expiration),
            'montant' => $format->montant($devis->total_ttc),
            'client' => (string) $devis->client()->first()?->nomAffiche(),
        ];
    }

    /**
     * @param Devis $devis
     * @param string $lien
     * @param Carbon|null $expireLe
     * @param User|null $auteur
     * @return DevisEnvoye
     */
    private static function message(Devis $devis, string $lien, ?Carbon $expireLe, ?User $auteur): DevisEnvoye
    {
        $donnees = self::presentation($devis);
        $donnees['lien'] = $lien;
        $donnees['fin_lien'] = $expireLe?->copy()->setTimezone(AutomatisationsDevis::fuseau())->format('d/m/Y');
        $sujet = (string) trans('envoi.' . $donnees['type'] . '.sujet', ['numero' => $donnees['numero'], 'entreprise' => $donnees['entreprise']], $donnees['langue']);

        return new DevisEnvoye($sujet, $donnees, $donnees['entreprise'], $donnees['entreprise_email'] ?? ($auteur?->email ?: null));
    }

    /**
     * Fin du lien : la fin du dernier jour de validité du devis, dans le
     * fuseau de l'entreprise.
     *
     * @param Devis $devis
     * @return Carbon
     */
    private static function expiration(Devis $devis): Carbon
    {
        if ($devis->date_expiration === null) {
            return now()->addDays(self::DUREE_SANS_VALIDITE_JOURS);
        }

        return Carbon::parse($devis->date_expiration->toDateString(), AutomatisationsDevis::fuseau())
            ->endOfDay()
            ->setTimezone((string) config('app.timezone', 'UTC'));
    }

    /**
     * @param EnvoiDocument $envoi
     * @return bool Vrai si l'envoi date de quelques secondes : un humain n'a pas encore pu lire l'e-mail.
     */
    private static function tropTot(EnvoiDocument $envoi): bool
    {
        $depart = $envoi->email_envoye_le ?? $envoi->created_at;

        return $depart !== null && $depart->copy()->addSeconds(self::DELAI_ROBOT_SECONDES)->isFuture();
    }
}
