<?php

namespace App\Http\Controllers;

use App\Models\Chantier;
use App\Models\Intervention;
use App\Services\Planning\FichePlanning;
use App\Services\Planning\GestionPlanning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Le planning des interventions (tâche 3.11, lot PL1, règles du 18 décembre 2026).
 *
 *  - Droits (déjà dans la matrice) : `planning.voir` pour lire ;
 *    `planning.creer`, `planning.modifier`, `planning.supprimer` pour écrire
 *    (Direction, Conducteur de travaux).
 *  - « Le sien » : celui qui voit le planning sans voir les chantiers (le
 *    Salarié terrain) ne voit que ses propres interventions. Les filtres
 *    par personne sont ignorés pour lui ; l'intervention d'un autre répond 404.
 *  - Lot PL2 : la vue du planning donne aussi les absences (congés
 *    validés) ; une intervention pendant un congé validé est en conflit.
 *  - Les règles sont dans GestionPlanning.
 */
class InterventionController extends Controller implements HasMiddleware
{
    private const RELATIONS = ['chantier.adresseChantier', 'utilisateur:id,name', 'createur:id,name'];

    private const PERIODE_MAX_JOURS = 62;

    /** La même personne est-elle planifiée ailleurs sur ce créneau ? */
    private const EN_CONFLIT = "(interventions.statut <> 'annulee' AND EXISTS ("
        . 'SELECT 1 FROM interventions autre WHERE autre.tenant_id = interventions.tenant_id '
        . 'AND autre.utilisateur_id = interventions.utilisateur_id AND autre.id <> interventions.id '
        . "AND autre.statut <> 'annulee' AND autre.debut_le < interventions.fin_le AND autre.fin_le > interventions.debut_le)) AS en_conflit";

    /** Lot PL2 : la personne a-t-elle un congé validé sur ce créneau ? */
    private const ABSENT = "(interventions.statut <> 'annulee' AND EXISTS ("
        . 'SELECT 1 FROM conges WHERE conges.tenant_id = interventions.tenant_id '
        . "AND conges.utilisateur_id = interventions.utilisateur_id AND conges.statut = 'validee' "
        . 'AND conges.debut_le < interventions.fin_le AND conges.fin_le > interventions.debut_le)) AS absent';

    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [
            new Middleware('can:planning.voir', only: ['index', 'show']),
            new Middleware('can:planning.creer', only: ['store']),
            new Middleware('can:planning.modifier', only: ['update', 'annuler', 'realiser']),
            new Middleware('can:planning.supprimer', only: ['destroy']),
        ];
    }

    /**
     * GET /api/planning --- les interventions d'une période.
     *
     * Query params : du, au (dates, obligatoires, 62 jours au plus),
     * utilisateur_id, chantier_id, statut. Sans filtre de statut, les
     * interventions annulées ne sont pas données.
     *
     * @param Request $request
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function index(Request $request): JsonResponse
    {
        $donnees = $request->validate([
            'du' => ['required', 'date'],
            'au' => ['required', 'date'],
            'utilisateur_id' => ['sometimes', 'nullable', 'integer'],
            'chantier_id' => ['sometimes', 'nullable', 'integer'],
            'statut' => ['sometimes', 'nullable', 'in:' . implode(',', array_keys(Intervention::STATUTS))],
        ]);
        $du = Carbon::parse((string) $donnees['du'], GestionPlanning::FUSEAU)->startOfDay();
        $au = Carbon::parse((string) $donnees['au'], GestionPlanning::FUSEAU)->startOfDay();
        if ($au->lessThan($du)) {
            throw ValidationException::withMessages(['au' => 'La fin de la période vient après son début.']);
        }
        // Compté en jours de calendrier, sans effet du changement d'heure.
        $jours = (int) round(Carbon::parse($du->toDateString(), 'UTC')->diffInDays(Carbon::parse($au->toDateString(), 'UTC')));
        if ($jours >= self::PERIODE_MAX_JOURS) {
            throw ValidationException::withMessages(['au' => sprintf('La période demandée couvre %d jours au plus.', self::PERIODE_MAX_JOURS)]);
        }
        $fuseau = (string) config('app.timezone');
        $debut = $du->copy()->setTimezone($fuseau);
        $fin = $au->copy()->addDay()->setTimezone($fuseau);
        $lecteur = $request->user();

        $requete = Intervention::query()
            ->select('interventions.*')
            ->selectRaw(self::EN_CONFLIT)
            ->selectRaw(self::ABSENT)
            ->with(self::RELATIONS)
            ->where('debut_le', '<', $fin)
            ->where('fin_le', '>', $debut);

        if (! FichePlanning::voitTout($lecteur)) {
            // « Le sien » : le filtre par personne est ignoré.
            $requete->where('utilisateur_id', $lecteur->getKey());
        } elseif (($donnees['utilisateur_id'] ?? null) !== null) {
            $requete->where('utilisateur_id', (int) $donnees['utilisateur_id']);
        }
        if (($donnees['chantier_id'] ?? null) !== null) {
            $requete->where('chantier_id', (int) $donnees['chantier_id']);
        }
        if (($donnees['statut'] ?? null) !== null) {
            $requete->where('statut', (string) $donnees['statut']);
        } else {
            $requete->where('statut', '!=', Intervention::ANNULEE);
        }

        $interventions = $requete->orderBy('debut_le')->orderBy('id')->limit(2000)->get();

        return response()->json([
            'du' => $du->toDateString(),
            'au' => $au->toDateString(),
            'perimetre' => FichePlanning::voitTout($lecteur) ? 'tout' : 'le_sien',
            'interventions' => $interventions->map(
                fn (Intervention $i): array => FichePlanning::intervention($i, $lecteur, (bool) $i->getAttribute('en_conflit'), true, (bool) $i->getAttribute('absent'))
            )->all(),
            // Lot PL2 : qui est absent sur la période (congés validés), sans le type du congé.
            'absences' => \App\Services\Planning\FicheConge::absences(
                $lecteur,
                $debut,
                $fin,
                FichePlanning::voitTout($lecteur) && ($donnees['utilisateur_id'] ?? null) !== null ? (int) $donnees['utilisateur_id'] : null
            ),
        ]);
    }

    /**
     * GET /api/interventions/{intervention}
     *
     * @param Request $request
     * @param int $intervention
     * @return JsonResponse
     */
    public function show(Request $request, int $intervention): JsonResponse
    {
        $fiche = $this->trouver($request, $intervention);

        return response()->json(FichePlanning::intervention($fiche, $request->user()));
    }

    /**
     * POST /api/interventions --- planifie une intervention par personne.
     *
     * Corps : `chantier_id`, `utilisateur_ids` (une à trente personnes),
     * `debut_le`, `fin_le`, `notes`, `confirmation` (pour passer outre un
     * conflit ; sans elle : 409).
     *
     * @param Request $request
     * @param GestionPlanning $planning
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function store(Request $request, GestionPlanning $planning): JsonResponse
    {
        $donnees = $request->validate([
            'chantier_id' => ['required', 'integer'],
            'utilisateur_ids' => ['required', 'array', 'min:1', 'max:30'],
            'utilisateur_ids.*' => ['integer', 'distinct'],
            'debut_le' => ['required', 'date'],
            'fin_le' => ['required', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'confirmation' => ['sometimes', 'boolean'],
        ]);
        $chantier = Chantier::query()->find($donnees['chantier_id']);
        if ($chantier === null) {
            throw ValidationException::withMessages(['chantier_id' => 'Ce chantier n\'existe pas.']);
        }

        $creees = $planning->planifier(
            $chantier,
            array_map('intval', $donnees['utilisateur_ids']),
            GestionPlanning::instant((string) $donnees['debut_le']),
            GestionPlanning::instant((string) $donnees['fin_le']),
            $donnees['notes'] ?? null,
            $request->boolean('confirmation'),
            $request->user()
        );

        return response()->json([
            'interventions' => $creees->map(fn (Intervention $i): array => FichePlanning::intervention($i->load(self::RELATIONS), $request->user()))->all(),
        ], 201);
    }

    /**
     * PUT /api/interventions/{intervention} --- modifie une intervention planifiée.
     *
     * @param Request $request
     * @param GestionPlanning $planning
     * @param int $intervention
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function update(Request $request, GestionPlanning $planning, int $intervention): JsonResponse
    {
        $fiche = $this->trouver($request, $intervention);
        $donnees = $request->validate([
            'chantier_id' => ['sometimes', 'required', 'integer'],
            'utilisateur_id' => ['sometimes', 'required', 'integer'],
            'debut_le' => ['sometimes', 'required', 'date'],
            'fin_le' => ['sometimes', 'required', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'confirmation' => ['sometimes', 'boolean'],
        ]);
        unset($donnees['confirmation']);
        foreach (['debut_le', 'fin_le'] as $champ) {
            if (array_key_exists($champ, $donnees)) {
                $donnees[$champ] = GestionPlanning::instant((string) $donnees[$champ]);
            }
        }
        $planning->modifier($fiche, $donnees, $request->boolean('confirmation'), $request->user());

        return response()->json(FichePlanning::intervention($fiche->refresh()->load(self::RELATIONS), $request->user()));
    }

    /**
     * POST /api/interventions/{intervention}/annuler --- motif obligatoire.
     *
     * @param Request $request
     * @param GestionPlanning $planning
     * @param int $intervention
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function annuler(Request $request, GestionPlanning $planning, int $intervention): JsonResponse
    {
        $fiche = $this->trouver($request, $intervention);
        $donnees = $request->validate(['motif' => ['sometimes', 'nullable', 'string', 'max:1000']]);
        $planning->annuler($fiche, $donnees['motif'] ?? null, $request->user());

        return response()->json(FichePlanning::intervention($fiche->refresh()->load(self::RELATIONS), $request->user()));
    }

    /**
     * POST /api/interventions/{intervention}/realiser
     *
     * @param Request $request
     * @param GestionPlanning $planning
     * @param int $intervention
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function realiser(Request $request, GestionPlanning $planning, int $intervention): JsonResponse
    {
        $fiche = $this->trouver($request, $intervention);
        $planning->realiser($fiche, $request->user());

        return response()->json(FichePlanning::intervention($fiche->refresh()->load(self::RELATIONS), $request->user()));
    }

    /**
     * DELETE /api/interventions/{intervention} --- seulement planifiée et à venir.
     *
     * @param Request $request
     * @param GestionPlanning $planning
     * @param int $intervention
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function destroy(Request $request, GestionPlanning $planning, int $intervention): JsonResponse
    {
        $planning->supprimer($this->trouver($request, $intervention), $request->user());

        return response()->json(null, 204);
    }

    /**
     * L'intervention demandée, dans le périmètre du lecteur.
     *
     * @param Request $request
     * @param int $id
     * @return Intervention
     */
    private function trouver(Request $request, int $id): Intervention
    {
        $lecteur = $request->user();

        return Intervention::query()
            ->with(self::RELATIONS)
            ->when(! FichePlanning::voitTout($lecteur), fn ($q) => $q->where('utilisateur_id', $lecteur->getKey()))
            ->findOrFail($id);
    }
}
