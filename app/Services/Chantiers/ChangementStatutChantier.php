<?php

namespace App\Services\Chantiers;

use App\Models\Chantier;
use App\Models\ChantierStatut;
use App\Models\User;
use App\Services\Devis\AutomatisationsDevis;
use App\States\Chantier\ChantierState;
use Illuminate\Http\Exceptions\HttpResponseException;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changement de statut d'un chantier (tâche 3.8, lot C2, règles du
 * 11 décembre 2026).
 *
 * Un passage se contrôle dans cet ordre :
 *  1. il doit être déclaré dans ChantierState::config() (sinon 422) ;
 *  2. ses conditions doivent être remplies (422) : « Planifié », « Confirmé »
 *     et « Prêt à démarrer » demandent les dates prévues et un responsable ;
 *     « En cours », depuis la préparation, demande un responsable ;
 *     « Réceptionné » demande la date de réception et les réserves ;
 *  3. un motif est obligatoire (422) pour mettre en pause, bloquer, annuler,
 *     et pour tout retour en arrière ;
 *  4. une confirmation est demandée (409) pour bloquer, annuler,
 *     réceptionner et clore.
 *
 * Le passage pose ensuite les dates tout seul : « En cours » la date réelle
 * de début, « Terminé » la date réelle de fin, « Réceptionné » la date de
 * réception et les réserves, « Soldé » la date du solde. Il écrit une ligne
 * d'historique et une entrée au journal, dans la même transaction.
 *
 * « SAV » se pose à la main pour l'instant ; il deviendra automatique avec
 * les tickets SAV. Depuis la tâche 3.15, lot C, « Soldé » se pose tout seul
 * quand tout est payé (voir ClotureFinanciere) ; il reste possible à la main.
 */
class ChangementStatutChantier
{
    /** Statuts qui demandent toujours un motif. */
    private const MOTIF_OBLIGATOIRE = ['en_pause', 'bloque', 'annule'];

    /** Statuts qui demandent une confirmation. */
    private const CONFIRMATION = ['bloque', 'annule', 'receptionne', 'clos'];

    /** Statuts de préparation qui demandent les dates prévues et un responsable. */
    private const PLANIFIES = ['planifie', 'confirme', 'pret_a_demarrer'];

    /**
     * @param string $depuis
     * @param string $vers
     * @return bool Vrai si la machine à états permet ce passage.
     */
    public static function permis(string $depuis, string $vers): bool
    {
        $connus = ChantierState::getStateMapping();

        return $connus->has($depuis) && $connus->has($vers) && ChantierState::config()->isTransitionAllowed($depuis, $vers);
    }

    /**
     * Un retour en arrière : un pas en arrière dans la préparation, des
     * reprises après un contrôle, ou un dossier clos rouvert pour un SAV.
     *
     * @param string $depuis
     * @param string $vers
     * @return bool
     */
    public static function retourArriere(string $depuis, string $vers): bool
    {
        $rangDepuis = array_search($depuis, StatutsChantier::PREPARATION, true);
        $rangVers = array_search($vers, StatutsChantier::PREPARATION, true);

        return ($rangDepuis !== false && $rangVers !== false && $rangVers < $rangDepuis)
            || ($depuis === 'en_attente_validation' && $vers === 'en_cours')
            || ($depuis === 'clos' && $vers === 'sav');
    }

    /**
     * @param string $depuis
     * @param string $vers
     * @return bool
     */
    public static function motifRequis(string $depuis, string $vers): bool
    {
        return in_array($vers, self::MOTIF_OBLIGATOIRE, true) || self::retourArriere($depuis, $vers);
    }

    /**
     * @param string $vers
     * @return bool
     */
    public static function confirmationRequise(string $vers): bool
    {
        return in_array($vers, self::CONFIRMATION, true);
    }

    /**
     * Les passages possibles depuis le statut du chantier, pour que
     * l'interface ne propose que ceux-là.
     *
     * @param Chantier $chantier
     * @return list<array{statut: string, libelle: string, motif_requis: bool, confirmation_requise: bool, retour_arriere: bool}>
     */
    public static function possibles(Chantier $chantier): array
    {
        $depuis = (string) $chantier->statut;
        $possibles = [];

        foreach (array_keys(StatutsChantier::LIBELLES) as $vers) {
            if (self::permis($depuis, $vers)) {
                $possibles[] = [
                    'statut' => $vers,
                    'libelle' => StatutsChantier::libelle($vers),
                    'motif_requis' => self::motifRequis($depuis, $vers),
                    // Tâche 3.15, lot C : solder un chantier où tout n'est pas payé demande une confirmation.
                    'confirmation_requise' => self::confirmationRequise($vers) || ($vers === 'solde' && ClotureFinanciere::raisonsDeConfirmer($chantier) !== []),
                    'retour_arriere' => self::retourArriere($depuis, $vers),
                ];
            }
        }

        return $possibles;
    }

    /**
     * Fait passer le chantier au statut visé.
     *
     * @param Chantier $chantier
     * @param string $vers Nom du statut visé.
     * @param User|null $auteur
     * @param array{motif?: string|null, confirmation?: bool, date_reception?: string|null, reserves?: bool|null, reserves_texte?: string|null} $donnees
     * @return Chantier
     *
     * @throws ValidationException Si le passage n'est pas permis, ou si une condition ou un motif manque (422).
     * @throws HttpResponseException Si la confirmation manque (409).
     */
    public function appliquer(Chantier $chantier, string $vers, ?User $auteur, array $donnees = []): Chantier
    {
        $depuis = (string) $chantier->statut;

        if (! self::permis($depuis, $vers)) {
            throw ValidationException::withMessages([
                'statut' => sprintf(
                    'Un chantier « %s » ne peut pas passer à « %s ».',
                    StatutsChantier::libelle($depuis),
                    StatutsChantier::libelle($vers)
                ),
            ]);
        }

        $aujourdhui = AutomatisationsDevis::aujourdhui();
        $motif = trim((string) ($donnees['motif'] ?? ''));
        $erreurs = $this->conditions($chantier, $depuis, $vers);

        if (self::motifRequis($depuis, $vers) && $motif === '') {
            $erreurs['motif'] = sprintf('Un motif est obligatoire pour passer à « %s ».', StatutsChantier::libelle($vers));
        }

        $reception = null;
        if ($vers === 'receptionne') {
            [$reception, $erreursReception] = $this->reception($chantier, $donnees, $aujourdhui);
            $erreurs = array_merge($erreurs, $erreursReception);
        }

        if ($vers === 'termine' && $chantier->fin_reelle_le === null && $chantier->debut_reel_le !== null
            && $chantier->debut_reel_le->toDateString() > $aujourdhui->toDateString()) {
            $erreurs['debut_reel_le'] = 'La date réelle de début est après aujourd\'hui : corrigez-la avant de terminer le chantier.';
        }

        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }

        // Tâche 3.15, lot C : solder à la main un chantier où il reste à facturer ou à payer demande une confirmation.
        if ($vers === 'solde' && ! ($donnees['confirmation'] ?? false)) {
            $raisons = ClotureFinanciere::raisonsDeConfirmer($chantier);
            if ($raisons !== []) {
                throw new HttpResponseException(response()->json([
                    'message' => 'Tout n\'est pas payé sur ce chantier. Confirmez le passage à « Soldé ».',
                    'motif' => 'confirmation_requise',
                    'statut' => $vers,
                    'raisons' => array_map(fn (string $raison): array => ['code' => $raison, 'message' => ClotureFinanciere::RAISONS[$raison]], $raisons),
                ], 409));
            }
        }

        if (self::confirmationRequise($vers) && ! ($donnees['confirmation'] ?? false)) {
            throw new HttpResponseException(response()->json([
                'message' => sprintf('Confirmez le passage du chantier à « %s ».', StatutsChantier::libelle($vers)),
                'motif' => 'confirmation_requise',
                'statut' => $vers,
            ], 409));
        }

        DB::transaction(function () use ($chantier, $depuis, $vers, $auteur, $motif, $reception, $aujourdhui): void {
            $valeurs = ['statut' => $vers, 'statut_change_le' => now()];

            // La date réelle de début se pose toute seule, sauf si une date de fin plus ancienne est déjà saisie.
            if ($vers === 'en_cours' && $chantier->debut_reel_le === null
                && ($chantier->fin_reelle_le === null || $chantier->fin_reelle_le->toDateString() >= $aujourdhui->toDateString())) {
                $valeurs['debut_reel_le'] = $aujourdhui->toDateString();
            }
            if ($vers === 'termine' && $chantier->fin_reelle_le === null) {
                $valeurs['fin_reelle_le'] = $aujourdhui->toDateString();
            }
            if ($reception !== null) {
                $valeurs = array_merge($valeurs, $reception);
            }
            if ($vers === 'solde' && $chantier->solde_le === null) {
                $valeurs['solde_le'] = now();
            }

            $chantier->forceFill($valeurs)->save();

            $ligne = new ChantierStatut();
            $ligne->forceFill([
                'chantier_id' => $chantier->getKey(),
                'statut_depuis' => $depuis,
                'statut_vers' => $vers,
                'motif' => $motif === '' ? null : $motif,
                'auteur_id' => $auteur?->getKey(),
                'change_le' => now(),
            ])->save();

            activity()
                ->performedOn($chantier)
                ->causedBy($auteur)
                ->event('statut')
                ->withProperties([
                    'de' => $depuis,
                    'vers' => $vers,
                    'motif' => $motif === '' ? null : $motif,
                    'retour_arriere' => self::retourArriere($depuis, $vers),
                ])
                ->log(sprintf(
                    'Chantier %s : %s → %s.',
                    $chantier->numero,
                    StatutsChantier::libelle($depuis),
                    StatutsChantier::libelle($vers)
                ));

            // Tâche 3.15, lot C : un chantier réceptionné alors que tout est déjà payé passe à « Soldé » dans la foulée.
            if ($vers === 'receptionne') {
                ClotureFinanciere::suivre($chantier, $auteur);
            }
        });

        return $chantier;
    }

    /**
     * Note la levée des réserves d'un chantier réceptionné avec réserves. Le
     * statut ne change pas.
     *
     * @param Chantier $chantier
     * @param string|null $date Jour de la levée (aujourd'hui par défaut).
     * @param User|null $auteur
     * @return Chantier
     *
     * @throws ValidationException Si le chantier n'a pas de réserves à lever, ou si la date est impossible.
     */
    public function leverReserves(Chantier $chantier, ?string $date, ?User $auteur): Chantier
    {
        if ($chantier->receptionne_le === null || $chantier->reception_avec_reserves !== true) {
            throw ValidationException::withMessages(['chantier' => 'Ce chantier n\'a pas été réceptionné avec des réserves.']);
        }
        if ($chantier->reserves_levees_le !== null) {
            throw ValidationException::withMessages(['chantier' => 'Les réserves de ce chantier sont déjà levées.']);
        }

        $aujourdhui = AutomatisationsDevis::aujourdhui()->toDateString();
        $jour = $date === null ? $aujourdhui : Carbon::parse($date)->toDateString();
        if ($jour > $aujourdhui) {
            throw ValidationException::withMessages(['date' => 'La levée des réserves ne peut pas être datée dans le futur.']);
        }
        if ($jour < $chantier->receptionne_le->toDateString()) {
            throw ValidationException::withMessages(['date' => 'La levée des réserves ne peut pas précéder la réception.']);
        }

        DB::transaction(function () use ($chantier, $jour, $auteur): void {
            $chantier->forceFill(['reserves_levees_le' => $jour])->save();

            activity()
                ->performedOn($chantier)
                ->causedBy($auteur)
                ->event('reserves_levees')
                ->withProperties(['date' => $jour])
                ->log(sprintf('Chantier %s : réserves levées.', $chantier->numero));
        });

        return $chantier;
    }

    /**
     * Corrige une réception déjà enregistrée : la date, les réserves, leur
     * texte (lot C2 bis, règles du 11 décembre 2026). Le statut ne change pas.
     *
     * La date de réception fait démarrer les garanties : la correction
     * demande un motif, et elle est journalisée avec les anciennes et les
     * nouvelles valeurs. Un champ absent garde sa valeur.
     *
     * @param Chantier $chantier
     * @param array{motif?: string|null, date_reception?: string|null, reserves?: bool|null, reserves_texte?: string|null} $donnees
     * @param User|null $auteur
     * @return Chantier
     *
     * @throws ValidationException Si le chantier n'est pas réceptionné, si le motif manque, ou si une valeur est impossible.
     */
    public function corrigerReception(Chantier $chantier, array $donnees, ?User $auteur): Chantier
    {
        if ($chantier->receptionne_le === null) {
            throw ValidationException::withMessages(['chantier' => 'Ce chantier n\'a pas été réceptionné : il n\'y a rien à corriger.']);
        }

        $erreurs = [];
        $motif = trim((string) ($donnees['motif'] ?? ''));
        if ($motif === '') {
            $erreurs['motif'] = 'Un motif est obligatoire pour corriger une réception.';
        }

        // La date : mêmes contrôles qu'à la réception, et pas après la levée des réserves.
        $aujourdhui = AutomatisationsDevis::aujourdhui()->toDateString();
        $jourAvant = $chantier->receptionne_le->toDateString();
        $jour = empty($donnees['date_reception']) ? $jourAvant : Carbon::parse((string) $donnees['date_reception'])->toDateString();
        if ($jour !== $jourAvant) {
            if ($jour > $aujourdhui) {
                $erreurs['date_reception'] = 'La réception ne peut pas être datée dans le futur.';
            } elseif ($chantier->debut_reel_le !== null && $jour < $chantier->debut_reel_le->toDateString()) {
                $erreurs['date_reception'] = 'La réception ne peut pas précéder le début des travaux.';
            } elseif ($chantier->reserves_levees_le !== null && $jour > $chantier->reserves_levees_le->toDateString()) {
                $erreurs['date_reception'] = 'La réception ne peut pas être datée après la levée des réserves.';
            }
        }

        // Les réserves : avec, leur texte est obligatoire ; déjà levées, elles ne disparaissent pas.
        $avecAvant = (bool) $chantier->reception_avec_reserves;
        $avec = ($donnees['reserves'] ?? null) === null ? $avecAvant : (bool) $donnees['reserves'];
        $texte = array_key_exists('reserves_texte', $donnees) ? trim((string) $donnees['reserves_texte']) : trim((string) $chantier->reserves);
        if (! $avec) {
            if ($chantier->reserves_levees_le !== null) {
                $erreurs['reserves'] = 'Les réserves de ce chantier sont déjà levées : la réception ne peut pas devenir « sans réserves ».';
            }
            $texte = '';
        } elseif ($texte === '') {
            $erreurs['reserves_texte'] = 'Décrivez les réserves.';
        }

        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }

        $avant = ['receptionne_le' => $jourAvant, 'reception_avec_reserves' => $avecAvant, 'reserves' => $chantier->reserves];
        $apres = ['receptionne_le' => $jour, 'reception_avec_reserves' => $avec, 'reserves' => $texte === '' ? null : $texte];
        $changements = [];
        foreach ($apres as $champ => $valeur) {
            if ($valeur !== $avant[$champ]) {
                $changements[$champ] = ['avant' => $avant[$champ], 'apres' => $valeur];
            }
        }
        // Sans changement, rien n'est écrit.
        if ($changements === []) {
            return $chantier;
        }

        DB::transaction(function () use ($chantier, $apres, $changements, $motif, $auteur): void {
            $chantier->forceFill($apres)->save();

            activity()
                ->performedOn($chantier)
                ->causedBy($auteur)
                ->event('reception_corrigee')
                ->withProperties(['changements' => $changements, 'motif' => $motif])
                ->log(sprintf('Chantier %s : réception corrigée.', $chantier->numero));
        });

        return $chantier;
    }

    /**
     * Ce qui manque au chantier pour entrer dans le statut visé.
     *
     * @param Chantier $chantier
     * @param string $depuis
     * @param string $vers
     * @return array<string, string> Champ => message.
     */
    private function conditions(Chantier $chantier, string $depuis, string $vers): array
    {
        $erreurs = [];
        $libelle = StatutsChantier::libelle($vers);
        $avance = ! self::retourArriere($depuis, $vers);

        if ($avance && in_array($vers, self::PLANIFIES, true)) {
            foreach (['debut_prevu_le' => 'La date de début prévue', 'fin_prevue_le' => 'La date de fin prévue'] as $champ => $nom) {
                if ($chantier->{$champ} === null) {
                    $erreurs[$champ] = sprintf('%s est obligatoire pour passer à « %s ».', $nom, $libelle);
                }
            }
        }

        $depuisPreparation = in_array($depuis, StatutsChantier::PREPARATION, true);
        if ($chantier->responsable_id === null
            && (($avance && in_array($vers, self::PLANIFIES, true)) || ($vers === 'en_cours' && $depuisPreparation))) {
            $erreurs['responsable_id'] = sprintf('Un responsable est obligatoire pour passer à « %s ».', $libelle);
        }
        // Tâche 3.9 : un chantier né d'un devis sans adresse ne se planifie pas et ne démarre pas sans adresse.
        if ($chantier->adresse_chantier_id === null
            && (($avance && in_array($vers, self::PLANIFIES, true)) || ($vers === 'en_cours' && $depuisPreparation))) {
            $erreurs['adresse_chantier_id'] = sprintf('L\'adresse du chantier est obligatoire pour passer à « %s ».', $libelle);
        }

        return $erreurs;
    }

    /**
     * Données de la réception : le jour, et les réserves.
     *
     * @param Chantier $chantier
     * @param array<string, mixed> $donnees
     * @param CarbonInterface $aujourdhui
     * @return array{0: array<string, mixed>, 1: array<string, string>} Les valeurs à enregistrer, et les erreurs.
     */
    private function reception(Chantier $chantier, array $donnees, CarbonInterface $aujourdhui): array
    {
        $erreurs = [];
        $jour = empty($donnees['date_reception']) ? $aujourdhui->toDateString() : Carbon::parse((string) $donnees['date_reception'])->toDateString();

        if ($jour > $aujourdhui->toDateString()) {
            $erreurs['date_reception'] = 'La réception ne peut pas être datée dans le futur.';
        } elseif ($chantier->debut_reel_le !== null && $jour < $chantier->debut_reel_le->toDateString()) {
            $erreurs['date_reception'] = 'La réception ne peut pas précéder le début des travaux.';
        }

        $avecReserves = $donnees['reserves'] ?? null;
        $texte = trim((string) ($donnees['reserves_texte'] ?? ''));
        if ($avecReserves === null) {
            $erreurs['reserves'] = 'Indiquez si la réception est faite avec ou sans réserves.';
        } elseif ($avecReserves && $texte === '') {
            $erreurs['reserves_texte'] = 'Décrivez les réserves.';
        }

        return [[
            'receptionne_le' => $jour,
            'reception_avec_reserves' => (bool) $avecReserves,
            'reserves' => $avecReserves && $texte !== '' ? $texte : null,
            'reserves_levees_le' => null,
        ], $erreurs];
    }
}
