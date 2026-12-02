<?php

namespace App\Services\Devis;

use App\Models\DerogationDevis;
use App\Models\Devis;
use App\Models\EtapePipeline;
use App\Models\Opportunite;
use App\Models\Parametre;
use App\Models\User;
use App\Notifications\AutomatisationDevis;
use App\Support\OrigineAction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Automatisations des devis (tâche 3.7, lot A, décisions du 2 décembre 2026).
 *
 * Quatre traitements, lancés chaque nuit pour chaque entreprise par la
 * commande `devis:automatisations` :
 *  1. un devis envoyé dont la validité est dépassée passe à « Expiré » ;
 *  2. une demande de dérogation restée sans réponse passe à « Expirée » ;
 *  3. une alerte de relance part vers l'auteur du devis (3, 7 puis 10 jours
 *     après l'envoi, délais réglés par la Direction) ;
 *  4. une alerte part quelques jours avant la fin de validité.
 *
 * Règles communes :
 *  - aucun e-mail ne part vers le client : l'application alerte, un humain agit ;
 *  - un brouillon n'expire jamais ; un devis en négociation n'expire pas tout
 *    seul et ne reçoit pas d'alerte de relance (il reçoit l'alerte de fin de
 *    validité) ;
 *  - chaque action est écrite au journal comme action du système, avec le nom
 *    de sa règle (OrigineAction) ;
 *  - les jours se comptent dans le fuseau métier (`app.fuseau_metier`,
 *    Europe/Paris par défaut), pas en UTC.
 *
 * Ce service travaille dans l'entreprise courante : l'appelant initialise
 * l'entreprise avant de l'utiliser.
 */
final class AutomatisationsDevis
{
    /**
     * Statuts « envoyé, sans réponse du client » : ils expirent et se relancent.
     *
     * @var list<string>
     */
    public const SANS_REPONSE = ['envoye', 'delivre', 'consulte', 'relance_1', 'relance_2'];

    /**
     * Statuts depuis lesquels une relance peut encore être notée.
     *
     * @var array<string, string> statut actuel => statut après la relance
     */
    public const RELANCE_SUIVANTE = [
        'envoye' => 'relance_1',
        'delivre' => 'relance_1',
        'consulte' => 'relance_1',
        'relance_1' => 'relance_2',
    ];

    public const REGLE_EXPIRATION = 'devis_expiration';

    public const REGLE_DEROGATION = 'derogation_expiree';

    public const REGLE_RELANCE = 'devis_relance';

    public const REGLE_FIN_VALIDITE = 'devis_fin_validite';

    /**
     * @param ChangementStatutDevis $changement
     */
    public function __construct(private readonly ChangementStatutDevis $changement)
    {
    }

    /**
     * Fuseau horaire dans lequel les jours sont comptés.
     *
     * @return string
     */
    public static function fuseau(): string
    {
        return (string) config('app.fuseau_metier', 'Europe/Paris');
    }

    /**
     * Le jour en cours, à minuit, dans le fuseau métier.
     *
     * @return Carbon
     */
    public static function aujourdhui(): Carbon
    {
        return now()->setTimezone(self::fuseau())->startOfDay();
    }

    /**
     * Délais de relance réglés par la Direction, en jours après l'envoi.
     *
     * @return array{1: int, 2: int, 3: int}
     */
    public static function delaisRelance(): array
    {
        return [
            1 => max(1, (int) Parametre::lire('relance_devis_1_jours')),
            2 => max(1, (int) Parametre::lire('relance_devis_2_jours')),
            3 => max(1, (int) Parametre::lire('relance_devis_3_jours')),
        ];
    }

    /**
     * Nombre de jours entiers entre l'envoi du devis et le jour donné.
     *
     * @param Devis $devis
     * @param Carbon|null $aujourdhui
     * @return int|null Null si le devis n'a pas de date d'envoi.
     */
    public static function joursDepuisEnvoi(Devis $devis, ?Carbon $aujourdhui = null): ?int
    {
        if ($devis->envoye_le === null) {
            return null;
        }

        $jour = ($aujourdhui ?? self::aujourdhui())->copy()->startOfDay();
        $envoi = $devis->envoye_le->copy()->setTimezone(self::fuseau())->startOfDay();

        return (int) round($envoi->diffInDays($jour, false));
    }

    /**
     * Lance les quatre traitements pour l'entreprise courante.
     *
     * @param Carbon|null $aujourdhui Jour à traiter (aujourd'hui par défaut).
     * @return array{devis_expires: int, derogations_expirees: int, alertes_relance: int, alertes_fin_validite: int}
     */
    public function executer(?Carbon $aujourdhui = null): array
    {
        $jour = ($aujourdhui ?? self::aujourdhui())->copy()->startOfDay();

        return [
            'devis_expires' => $this->expirerDevis($jour),
            'derogations_expirees' => $this->expirerDerogations($jour),
            'alertes_relance' => $this->alerterRelances($jour),
            'alertes_fin_validite' => $this->alerterFinsDeValidite($jour),
        ];
    }

    /**
     * Passe à « Expiré » les devis envoyés dont la validité est dépassée.
     * La date de fin de validité est le dernier jour valable : le devis
     * expire le lendemain. Chaque version et chaque avenant a sa propre date.
     *
     * @param Carbon $jour
     * @return int Nombre de devis expirés.
     */
    public function expirerDevis(Carbon $jour): int
    {
        $nombre = 0;
        $devis = Devis::query()
            ->whereIn('statut', self::SANS_REPONSE)
            ->whereNotNull('date_expiration')
            ->whereDate('date_expiration', '<', $jour->toDateString())
            ->orderBy('id')
            ->get();

        foreach ($devis as $element) {
            try {
                $date = $element->date_expiration->format('d/m/Y');

                OrigineAction::systeme(self::REGLE_EXPIRATION, fn () => $this->changement->appliquer(
                    $element,
                    'expire',
                    null,
                    ['motif' => 'Fin de validité dépassée (' . $date . ').']
                ));

                $this->prevenir($element->auteur()->first(), $element, AutomatisationDevis::DEVIS_EXPIRE, [
                    'date' => $date,
                    'regle' => self::REGLE_EXPIRATION,
                ]);
                $nombre++;
            } catch (Throwable $erreur) {
                // Un devis en échec ne bloque pas les suivants.
                report($erreur);
            }
        }

        return $nombre;
    }

    /**
     * Passe à « Expirée » les demandes de dérogation en attente :
     *  - depuis plus de `derogation_expiration_jours` jours ;
     *  - ou dont le devis n'est plus un brouillon (décidé, supprimé).
     * Le devis revient « En préparation » s'il n'attend plus rien ; le
     * demandeur est prévenu.
     *
     * @param Carbon $jour
     * @return int Nombre de demandes expirées.
     */
    public function expirerDerogations(Carbon $jour): int
    {
        $nombre = 0;
        $delai = max(1, (int) Parametre::lire('derogation_expiration_jours'));
        $demandes = DerogationDevis::query()
            ->where('statut', DerogationDevis::EN_ATTENTE)
            ->orderBy('id')
            ->get();

        foreach ($demandes as $demande) {
            try {
                $devis = Devis::withTrashed()->find($demande->devis_id);
                $brouillon = $devis !== null
                    && ! $devis->trashed()
                    && in_array((string) $devis->statut, StatutsDevis::BROUILLON, true);

                $jours = $demande->demandee_le === null
                    ? $delai
                    : (int) round($demande->demandee_le->copy()->setTimezone(self::fuseau())->startOfDay()->diffInDays($jour, false));

                if ($brouillon && $jours < $delai) {
                    continue;
                }

                $motif = $brouillon
                    ? sprintf('Elle est restée sans réponse pendant %d jours. Vous pouvez en refaire une.', $delai)
                    : 'Le devis n\'est plus en préparation.';

                OrigineAction::systeme(self::REGLE_DEROGATION, function () use ($demande, $devis, $brouillon, $motif): void {
                    DB::transaction(function () use ($demande, $devis, $brouillon, $motif): void {
                        $demande->update([
                            'statut' => DerogationDevis::EXPIREE,
                            'motif_decision' => 'Expirée automatiquement. ' . $motif,
                            'decidee_le' => now(),
                        ]);

                        if ($devis === null) {
                            return;
                        }

                        activity()
                            ->performedOn($devis)
                            ->event('derogation_expiree')
                            ->withProperties([
                                'derogation_id' => $demande->getKey(),
                                'type_seuil' => $demande->type_seuil,
                                'valeur_demandee' => (float) $demande->valeur_demandee,
                            ])
                            ->log(sprintf('Devis %s : dérogation expirée.', $devis->numero));

                        $autres = DerogationDevis::query()
                            ->where('devis_id', $devis->getKey())
                            ->where('statut', DerogationDevis::EN_ATTENTE)
                            ->exists();
                        if ($brouillon && ! $autres && (string) $devis->statut === 'en_attente_derogation') {
                            $this->changement->appliquer($devis, 'en_preparation', null);
                        }
                    });
                });

                if ($devis !== null) {
                    $this->prevenir($demande->demandeur()->first(), $devis, AutomatisationDevis::DEROGATION_EXPIREE, [
                        'motif' => $motif,
                        'derogation_id' => $demande->getKey(),
                        'regle' => self::REGLE_DEROGATION,
                    ]);
                }
                $nombre++;
            } catch (Throwable $erreur) {
                report($erreur);
            }
        }

        return $nombre;
    }

    /**
     * Alerte l'auteur d'un devis resté sans réponse : niveau 1 et 2 (relance
     * à faire), niveau 3 (appeler le client ou clore l'affaire). Chaque
     * niveau part une seule fois par devis.
     *
     * Aucune alerte si le client ou le contact de l'affaire a demandé à ne
     * plus être démarché, ni si l'affaire est déjà gagnée (sauf avenant).
     *
     * @param Carbon $jour
     * @return int Nombre d'alertes envoyées.
     */
    public function alerterRelances(Carbon $jour): int
    {
        $nombre = 0;
        $delais = self::delaisRelance();
        $devis = Devis::query()
            ->whereIn('statut', self::SANS_REPONSE)
            ->whereNotNull('envoye_le')
            ->where('relance_alerte_niveau', '<', 3)
            ->with(['opportunite.etape', 'opportunite.contact'])
            ->orderBy('id')
            ->get();

        foreach ($devis as $element) {
            try {
                $jours = (int) self::joursDepuisEnvoi($element, $jour);
                $niveau = match (true) {
                    $jours >= $delais[3] => 3,
                    $jours >= $delais[2] => 2,
                    $jours >= $delais[1] => 1,
                    default => 0,
                };

                if ($niveau <= (int) $element->relance_alerte_niveau || self::relanceExclue($element, $element->opportunite)) {
                    continue;
                }

                // Relance déjà notée par le commercial : le niveau est retenu, sans alerte.
                $dejaFaite = ($niveau === 1 && in_array($element->statut, ['relance_1', 'relance_2'], true))
                    || ($niveau === 2 && $element->statut === 'relance_2');

                $element->forceFill(['relance_alerte_niveau' => $niveau])->save();
                if ($dejaFaite) {
                    continue;
                }

                OrigineAction::systeme(self::REGLE_RELANCE, fn () => activity()
                    ->performedOn($element)
                    ->event('alerte_relance')
                    ->withProperties(['niveau' => $niveau, 'jours' => $jours])
                    ->log(sprintf('Devis %s : alerte de relance n° %d (%d jours sans réponse).', $element->numero, $niveau, $jours)));

                $this->prevenir($element->auteur()->first(), $element, 'relance_' . $niveau, [
                    'jours' => $jours,
                    'niveau' => $niveau,
                    'regle' => self::REGLE_RELANCE,
                ]);
                $nombre++;
            } catch (Throwable $erreur) {
                report($erreur);
            }
        }

        return $nombre;
    }

    /**
     * Alerte l'auteur quelques jours avant la fin de validité d'un devis
     * envoyé (négociation comprise). Une seule alerte par devis.
     *
     * @param Carbon $jour
     * @return int Nombre d'alertes envoyées.
     */
    public function alerterFinsDeValidite(Carbon $jour): int
    {
        $nombre = 0;
        $avant = max(0, (int) Parametre::lire('devis_alerte_fin_validite_jours'));
        $devis = Devis::query()
            ->whereIn('statut', StatutsDevis::ENVOYE)
            ->whereNotNull('date_expiration')
            ->whereNull('fin_validite_alertee_le')
            ->whereDate('date_expiration', '>=', $jour->toDateString())
            ->whereDate('date_expiration', '<=', $jour->copy()->addDays($avant)->toDateString())
            ->orderBy('id')
            ->get();

        foreach ($devis as $element) {
            try {
                $restant = (int) round($jour->diffInDays(Carbon::parse($element->date_expiration->toDateString(), self::fuseau())->startOfDay(), false));
                $element->forceFill(['fin_validite_alertee_le' => now()])->save();

                OrigineAction::systeme(self::REGLE_FIN_VALIDITE, fn () => activity()
                    ->performedOn($element)
                    ->event('alerte_fin_validite')
                    ->withProperties(['jours_restants' => $restant, 'date_expiration' => $element->date_expiration->toDateString()])
                    ->log(sprintf('Devis %s : alerte de fin de validité (%s).', $element->numero, $element->date_expiration->format('d/m/Y'))));

                $this->prevenir($element->auteur()->first(), $element, AutomatisationDevis::FIN_VALIDITE, [
                    'jours' => $restant,
                    'date' => $element->date_expiration->format('d/m/Y'),
                    'regle' => self::REGLE_FIN_VALIDITE,
                ]);
                $nombre++;
            } catch (Throwable $erreur) {
                report($erreur);
            }
        }

        return $nombre;
    }

    /**
     * Une relance est-elle exclue pour ce devis ? Oui si le client ou le
     * contact de l'affaire a demandé à ne plus être démarché, ou si l'affaire
     * est déjà gagnée (un avenant vit sur une affaire gagnée : il reste relançable).
     *
     * @param Devis $devis
     * @param Opportunite|null $affaire Affaire du devis, avec `etape` et `contact`.
     * @return bool
     */
    public static function relanceExclue(Devis $devis, ?Opportunite $affaire): bool
    {
        $client = $devis->client()->first();
        if ($client !== null && $client->prospectionBloquee($affaire?->contact)) {
            return true;
        }

        return $devis->devis_parent_id === null
            && $affaire?->etape?->type === EtapePipeline::TYPE_GAGNEE;
    }

    /**
     * Affaire du devis, relue en entier avec son étape et son contact.
     *
     * @param Devis $devis
     * @return Opportunite|null
     */
    public static function affaireDe(Devis $devis): ?Opportunite
    {
        return $devis->opportunite_id === null
            ? null
            : Opportunite::query()->with(['etape', 'contact'])->find($devis->opportunite_id);
    }

    /**
     * Filtre de liste « À relancer » : devis envoyés, sans réponse, dont le
     * délai de la prochaine relance (ou de l'appel) est atteint.
     *
     * @param Builder<Devis> $requete
     * @return void
     */
    public static function filtrerARelancer(Builder $requete): void
    {
        $delais = self::delaisRelance();
        $jour = self::aujourdhui();
        // Envoyé il y a N jours ou plus = envoyé avant la fin du jour (aujourd'hui - N).
        $limite = fn (int $jours): Carbon => $jour->copy()->subDays($jours)->addDay()->utc();
        $table = $requete->getModel()->getTable();

        $requete
            ->whereNotNull($table . '.envoye_le')
            ->where(function (Builder $q) use ($table, $limite, $delais): void {
                $q->where(fn (Builder $a) => $a
                    ->whereIn($table . '.statut', ['envoye', 'delivre', 'consulte'])
                    ->where($table . '.envoye_le', '<', $limite($delais[1])))
                    ->orWhere(fn (Builder $b) => $b
                        ->where($table . '.statut', 'relance_1')
                        ->where($table . '.envoye_le', '<', $limite($delais[2])))
                    ->orWhere(fn (Builder $c) => $c
                        ->where($table . '.statut', 'relance_2')
                        ->where($table . '.envoye_le', '<', $limite($delais[3])));
            })
            ->whereHas('client', fn (Builder $c) => $c->whereNull('ne_plus_demarcher_le'))
            ->whereDoesntHave('opportunite.contact', fn (Builder $c) => $c->whereNotNull('ne_plus_demarcher_le'))
            ->where(function (Builder $q) use ($table): void {
                $q->whereNotNull($table . '.devis_parent_id')
                    ->orWhereDoesntHave('opportunite.etape', fn (Builder $e) => $e->where('type', EtapePipeline::TYPE_GAGNEE));
            });
    }

    /**
     * Bloc `relance` de la fiche d'un devis : où en est la relance, et ce
     * que l'application propose.
     *
     * @param Devis $devis
     * @return array{relance: array<string, mixed>|null}
     */
    public static function pour(Devis $devis): array
    {
        $statut = (string) $devis->statut;
        if (! in_array($statut, self::SANS_REPONSE, true) || $devis->envoye_le === null) {
            return ['relance' => null];
        }

        $delais = self::delaisRelance();
        $jours = (int) self::joursDepuisEnvoi($devis);
        $suivante = self::RELANCE_SUIVANTE[$statut] ?? null;
        $delai = match ($suivante) {
            'relance_1' => $delais[1],
            'relance_2' => $delais[2],
            default => $delais[3],
        };
        $exclue = self::relanceExclue($devis, self::affaireDe($devis));

        return ['relance' => [
            'jours_depuis_envoi' => $jours,
            'relances_faites' => match ($statut) {
                'relance_1' => 1,
                'relance_2' => 2,
                default => 0,
            },
            // relance_1, relance_2, ou `appel` quand les deux relances sont faites.
            'prochaine' => $suivante ?? 'appel',
            'prevue_a_jours' => $delai,
            'a_relancer' => ! $exclue && $jours >= $delai,
            'exclue' => $exclue,
            'derniere_alerte' => (int) $devis->relance_alerte_niveau,
        ]];
    }

    /**
     * Envoie une alerte interne. Un envoi en échec ne bloque rien.
     *
     * @param User|null $destinataire
     * @param Devis $devis
     * @param string $evenement
     * @param array<string, mixed> $contexte
     * @return void
     */
    private function prevenir(?User $destinataire, Devis $devis, string $evenement, array $contexte): void
    {
        if ($destinataire === null || ! AccesDevis::peutVoir($destinataire, $devis)) {
            return;
        }

        try {
            $destinataire->notify(new AutomatisationDevis($devis, $evenement, $contexte));
        } catch (Throwable $erreur) {
            report($erreur);
        }
    }
}
