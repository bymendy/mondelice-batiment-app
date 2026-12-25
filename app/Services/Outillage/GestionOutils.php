<?php

namespace App\Services\Outillage;

use App\Models\Chantier;
use App\Models\Outil;
use App\Models\OutilEvenement;
use App\Models\User;
use App\Services\Devis\AutomatisationsDevis;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * La vie d'un outil (tâche 3.10, lot A5, règles du 16 décembre 2026).
 *
 * Mouvements :
 *  - `sortie` : vers un chantier (ni annulé ni clos) ou vers une personne de
 *    l'entreprise. Seul un outil « en service » sort. Un outil déjà sorti
 *    passe d'un chantier à un autre, ou d'une personne à une autre, sans
 *    repasser par le dépôt ;
 *  - `retour` : au dépôt. Un outil qui revient de réparation redevient
 *    « en service » ;
 *  - `reparation` : l'outil part chez un réparateur.
 *
 * États :
 *  - `panne` : se déclare avec une note ; l'outil reste où il est ;
 *  - `remise_en_service` : un outil en panne réparé sur place ;
 *  - `perte` (perdu ou volé) et `rebut` : motif et confirmation ; l'outil
 *    sort de l'inventaire, sa fiche reste ;
 *  - `retrouve` : un outil perdu revient, en service, au dépôt. Un outil mis
 *    au rebut ne revient pas.
 *
 * Contrôles :
 *  - `controle` : date, résultat, note. La date du prochain contrôle est
 *    celle qui est donnée ; sinon, elle se calcule avec la périodicité de la
 *    fiche ; sans périodicité, elle est vidée.
 *
 * Chaque événement garde l'état et la place avant et après, et s'écrit au
 * journal, dans la même transaction. Un événement ne se modifie pas.
 */
class GestionOutils
{
    /** Types qui demandent une note (motif). */
    private const NOTE_OBLIGATOIRE = ['panne', 'perte', 'retrouve', 'rebut'];

    /** Types qui demandent une confirmation. */
    private const CONFIRMATION = ['perte', 'rebut'];

    /**
     * Événements possibles sur un outil, selon son état et sa place, pour
     * que l'interface ne propose que ceux-là.
     *
     * @param Outil $outil
     * @return list<string>
     */
    public static function actions(Outil $outil): array
    {
        $ailleurs = (string) $outil->place !== Outil::DEPOT;

        return match ((string) $outil->etat) {
            Outil::EN_SERVICE => array_values(array_filter(['sortie', $ailleurs ? 'retour' : null, 'reparation', 'panne', 'perte', 'rebut', 'controle'])),
            Outil::EN_PANNE => array_values(array_filter([$ailleurs ? 'retour' : null, 'reparation', 'remise_en_service', 'perte', 'rebut', 'controle'])),
            Outil::EN_REPARATION => ['retour', 'perte', 'rebut'],
            Outil::PERDU => ['retrouve', 'rebut'],
            default => [],
        };
    }

    /**
     * Enregistre un événement et met la fiche de l'outil à jour.
     *
     * @param Outil $outil
     * @param string $type Un des types de OutilEvenement::TYPES.
     * @param array{date?: string|null, note?: string|null, confirmation?: bool, chantier_id?: int|null, detenteur_id?: int|null, reparateur?: string|null, resultat?: string|null, prochain_controle_le?: string|null} $donnees
     * @param User|null $auteur
     * @return OutilEvenement
     *
     * @throws ValidationException Si l'événement n'est pas possible, ou si une donnée manque.
     * @throws HttpResponseException Si la confirmation manque (409).
     */
    public function enregistrer(Outil $outil, string $type, array $donnees, ?User $auteur): OutilEvenement
    {
        if (! in_array($type, self::actions($outil), true)) {
            throw ValidationException::withMessages(['type' => $this->refus($outil, $type)]);
        }

        $jour = $this->jour($donnees['date'] ?? null);
        $note = trim((string) ($donnees['note'] ?? ''));
        $note = $note === '' ? null : $note;
        if ($note === null && in_array($type, self::NOTE_OBLIGATOIRE, true)) {
            throw ValidationException::withMessages(['note' => sprintf('Une note est obligatoire : %s.', mb_strtolower(OutilEvenement::TYPES[$type]))]);
        }

        // Ce qui change sur la fiche, et ce que l'événement retient.
        $fiche = [];
        $plus = ['chantier_id' => null, 'detenteur_id' => null, 'reparateur' => null, 'resultat' => null];
        $depot = ['place' => Outil::DEPOT, 'chantier_id' => null, 'detenteur_id' => null, 'reparateur' => null];

        switch ($type) {
            case 'sortie':
                [$fiche, $plus] = $this->sortie($outil, $donnees, $plus);
                break;
            case 'retour':
                $fiche = $depot + ((string) $outil->etat === Outil::EN_REPARATION ? ['etat' => Outil::EN_SERVICE] : []);
                break;
            case 'reparation':
                $reparateur = trim((string) ($donnees['reparateur'] ?? ''));
                if ($reparateur === '') {
                    throw ValidationException::withMessages(['reparateur' => 'Indiquez chez qui l\'outil part en réparation.']);
                }
                $fiche = ['etat' => Outil::EN_REPARATION, 'place' => Outil::REPARATION, 'chantier_id' => null, 'detenteur_id' => null, 'reparateur' => $reparateur];
                $plus['reparateur'] = $reparateur;
                break;
            case 'panne':
                $fiche = ['etat' => Outil::EN_PANNE];
                break;
            case 'remise_en_service':
                $fiche = ['etat' => Outil::EN_SERVICE];
                break;
            case 'perte':
                $fiche = ['etat' => Outil::PERDU];
                break;
            case 'retrouve':
                $fiche = $depot + ['etat' => Outil::EN_SERVICE];
                break;
            case 'rebut':
                $fiche = $depot + ['etat' => Outil::REBUT];
                break;
            case 'controle':
                [$fiche, $plus] = $this->controle($outil, $donnees, $jour, $plus);
                break;
        }

        if (in_array($type, self::CONFIRMATION, true) && empty($donnees['confirmation'])) {
            throw new HttpResponseException(response()->json([
                'message' => sprintf('Confirmez : %s de l\'outil %s. Il sortira de l\'inventaire.', mb_strtolower(OutilEvenement::TYPES[$type]), $outil->numero),
                'motif' => 'confirmation_requise',
            ], 409));
        }

        return DB::transaction(function () use ($outil, $type, $jour, $note, $fiche, $plus, $auteur): OutilEvenement {
            $avant = ['etat' => (string) $outil->etat, 'place' => (string) $outil->place, 'chantier_id' => $outil->chantier_id === null ? null : (int) $outil->chantier_id];
            $outil->forceFill($fiche)->save();

            $evenement = new OutilEvenement();
            $evenement->forceFill([
                'outil_id' => $outil->getKey(),
                'type' => $type,
                'date_evenement' => $jour,
                'etat_avant' => $avant['etat'],
                'etat_apres' => (string) $outil->etat,
                'place_avant' => $avant['place'],
                'place_apres' => (string) $outil->place,
                'chantier_id' => $plus['chantier_id'],
                'detenteur_id' => $plus['detenteur_id'],
                'reparateur' => $plus['reparateur'],
                'resultat' => $plus['resultat'],
                'note' => $note,
                'cree_par' => $auteur?->getKey(),
            ])->save();

            activity()
                ->performedOn($outil)
                ->causedBy($auteur)
                ->event('outil_' . $type)
                ->withProperties([
                    'evenement_id' => $evenement->getKey(),
                    'date' => $jour,
                    'etat' => ['de' => $avant['etat'], 'vers' => (string) $outil->etat],
                    'place' => ['de' => $avant['place'], 'vers' => (string) $outil->place],
                    'chantier_id' => $plus['chantier_id'],
                    // Tâche 3.15, lot E : le chantier où était l'outil avant ce mouvement (fil du chantier).
                    'chantier_avant_id' => $avant['chantier_id'],
                    'detenteur_id' => $plus['detenteur_id'],
                    'reparateur' => $plus['reparateur'],
                    'resultat' => $plus['resultat'],
                    'note' => $note,
                ])
                ->log(sprintf('Outil %s : %s.', $outil->numero, mb_strtolower(OutilEvenement::TYPES[$type])));

            return $evenement;
        });
    }

    /**
     * Sortie vers un chantier ou vers une personne.
     *
     * @param Outil $outil
     * @param array<string, mixed> $donnees
     * @param array<string, mixed> $plus
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} Ce qui change sur la fiche, ce que l'événement retient.
     *
     * @throws ValidationException
     */
    private function sortie(Outil $outil, array $donnees, array $plus): array
    {
        $chantierId = $donnees['chantier_id'] ?? null;
        $detenteurId = $donnees['detenteur_id'] ?? null;
        if (($chantierId === null) === ($detenteurId === null)) {
            throw ValidationException::withMessages(['chantier_id' => 'Une sortie va vers un chantier ou vers une personne : indiquez l\'un des deux, pas les deux.']);
        }

        if ($chantierId !== null) {
            $chantier = Chantier::query()->find($chantierId);
            if ($chantier === null) {
                throw ValidationException::withMessages(['chantier_id' => 'Ce chantier n\'existe pas.']);
            }
            if (in_array((string) $chantier->statut, ['annule', 'clos'], true)) {
                throw ValidationException::withMessages(['chantier_id' => 'On ne sort pas un outil pour un chantier annulé ou clos.']);
            }
            if ((string) $outil->place === Outil::CHANTIER && (int) $outil->chantier_id === (int) $chantier->getKey()) {
                throw ValidationException::withMessages(['chantier_id' => 'L\'outil est déjà sur ce chantier.']);
            }
            $plus['chantier_id'] = $chantier->getKey();

            return [['place' => Outil::CHANTIER, 'chantier_id' => $chantier->getKey(), 'detenteur_id' => null, 'reparateur' => null], $plus];
        }

        $personne = User::query()->where('tenant_id', $outil->tenant_id)->find($detenteurId);
        if ($personne === null) {
            throw ValidationException::withMessages(['detenteur_id' => 'Cette personne ne fait pas partie de l\'entreprise.']);
        }
        if ((string) $outil->place === Outil::PERSONNE && (int) $outil->detenteur_id === (int) $personne->getKey()) {
            throw ValidationException::withMessages(['detenteur_id' => 'L\'outil est déjà confié à cette personne.']);
        }
        $plus['detenteur_id'] = $personne->getKey();

        return [['place' => Outil::PERSONNE, 'chantier_id' => null, 'detenteur_id' => $personne->getKey(), 'reparateur' => null], $plus];
    }

    /**
     * Contrôle : résultat obligatoire ; date du prochain contrôle donnée, ou
     * calculée avec la périodicité de la fiche.
     *
     * @param Outil $outil
     * @param array<string, mixed> $donnees
     * @param string $jour Date du contrôle.
     * @param array<string, mixed> $plus
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     *
     * @throws ValidationException
     */
    private function controle(Outil $outil, array $donnees, string $jour, array $plus): array
    {
        $resultat = (string) ($donnees['resultat'] ?? '');
        if (! array_key_exists($resultat, OutilEvenement::RESULTATS)) {
            throw ValidationException::withMessages(['resultat' => 'Indiquez le résultat du contrôle : conforme, à surveiller ou non conforme.']);
        }
        $plus['resultat'] = $resultat;

        $prochain = null;
        if (! empty($donnees['prochain_controle_le'])) {
            $prochain = Carbon::parse((string) $donnees['prochain_controle_le'])->toDateString();
            if ($prochain <= $jour) {
                throw ValidationException::withMessages(['prochain_controle_le' => 'Le prochain contrôle vient après celui-ci.']);
            }
        } elseif ($outil->controle_periodicite_mois !== null) {
            $prochain = Carbon::parse($jour)->addMonthsNoOverflow((int) $outil->controle_periodicite_mois)->toDateString();
        }

        return [['prochain_controle_le' => $prochain], $plus];
    }

    /**
     * @param Outil $outil
     * @param string $type
     * @return string Pourquoi cet événement n'est pas possible.
     */
    private function refus(Outil $outil, string $type): string
    {
        $etat = Outil::ETATS[(string) $outil->etat] ?? (string) $outil->etat;

        return match (true) {
            ! array_key_exists($type, OutilEvenement::TYPES) => 'Cet événement n\'existe pas.',
            $type === 'sortie' => sprintf('Seul un outil « En service » sort. Cet outil est « %s ».', $etat),
            $type === 'retour' && (string) $outil->place === Outil::DEPOT => 'Cet outil est déjà au dépôt.',
            (string) $outil->etat === Outil::REBUT => 'Cet outil est mis au rebut : il ne change plus.',
            default => sprintf('« %s » n\'est pas possible pour un outil « %s ».', OutilEvenement::TYPES[$type], $etat),
        };
    }

    /**
     * @param string|null $date
     * @return string Le jour de l'événement : aujourd'hui par défaut, jamais dans le futur.
     *
     * @throws ValidationException
     */
    private function jour(?string $date): string
    {
        $aujourdhui = AutomatisationsDevis::aujourdhui()->toDateString();
        $jour = $date === null || trim($date) === '' ? $aujourdhui : Carbon::parse($date)->toDateString();
        if ($jour > $aujourdhui) {
            throw ValidationException::withMessages(['date' => 'Un événement ne peut pas être daté dans le futur.']);
        }

        return $jour;
    }
}
