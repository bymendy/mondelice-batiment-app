<?php

namespace App\Http\Controllers;

use App\Models\Chantier;
use App\Models\Pointage;
use App\Models\User;
use App\Services\Planning\GestionPlanning;
use App\Services\Pointages\FichePointage;
use App\Services\Pointages\GestionPointages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Les pointages d'heures (tâche 3.12, règles du 18 décembre 2026).
 *
 *  - Voir : `pointages.voir`. Chacun dans son périmètre : tout pour ceux qui
 *    corrigent, le sien pour celui qui pointe sans corriger, les chantiers
 *    dont il est responsable pour celui qui voit sans pointer.
 *  - Pointer : `pointages.creer`. Pour quelqu'un d'autre : il faut pouvoir corriger.
 *  - Corriger : `pointages.corriger` ou `pointages.modifier`. Annuler pour
 *    tous : `pointages.corriger` ou `pointages.supprimer`.
 *  - Rien n'est jamais modifié ni effacé.
 */
class PointageController extends Controller
{
    private const PERIODE_MAX_JOURS = 62;

    private const HEURE = 'date_format:H:i';

    /**
     * GET /api/pointages --- les pointages d'une période, avec les totaux d'heures.
     *
     * Query params : du, au (obligatoires, 62 jours au plus), utilisateur_id,
     * chantier_id, statut (actif par défaut, corrige, annule, tous),
     * signales (1 : longue journée, ou pendant un congé).
     *
     * @param Request $request
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function index(Request $request): JsonResponse
    {
        $lecteur = $request->user();
        abort_unless($lecteur->can('pointages.voir'), 403);
        $donnees = $request->validate([
            'du' => ['required', 'date'],
            'au' => ['required', 'date'],
            'utilisateur_id' => ['sometimes', 'nullable', 'integer'],
            'chantier_id' => ['sometimes', 'nullable', 'integer'],
            'statut' => ['sometimes', 'nullable', Rule::in([...array_keys(Pointage::STATUTS), 'tous'])],
            'signales' => ['sometimes', 'boolean'],
        ]);
        $du = Carbon::parse((string) $donnees['du'], GestionPlanning::FUSEAU)->startOfDay();
        $au = Carbon::parse((string) $donnees['au'], GestionPlanning::FUSEAU)->startOfDay();
        if ($au->lessThan($du)) {
            throw ValidationException::withMessages(['au' => 'La fin de la période vient après son début.']);
        }
        $jours = (int) round(Carbon::parse($du->toDateString(), 'UTC')->diffInDays(Carbon::parse($au->toDateString(), 'UTC')));
        if ($jours >= self::PERIODE_MAX_JOURS) {
            throw ValidationException::withMessages(['au' => sprintf('La période demandée couvre %d jours au plus.', self::PERIODE_MAX_JOURS)]);
        }

        $perimetre = GestionPointages::perimetre($lecteur);
        $selection = GestionPointages::visibles($lecteur)->whereBetween('jour', [$du->toDateString(), $au->toDateString()]);
        // Celui qui ne voit que les siens ne filtre pas par personne.
        if ($perimetre !== 'le_sien' && ($donnees['utilisateur_id'] ?? null) !== null) {
            $selection->where('utilisateur_id', (int) $donnees['utilisateur_id']);
        }
        if (($donnees['chantier_id'] ?? null) !== null) {
            $selection->where('chantier_id', (int) $donnees['chantier_id']);
        }
        if ($request->boolean('signales')) {
            $selection->where(fn ($q) => $q->where('signale_longue_journee', true)->orWhere('pendant_conge', true));
        }
        $statut = (string) ($donnees['statut'] ?? Pointage::ACTIF);

        $pointages = (clone $selection)
            ->when($statut !== 'tous', fn ($q) => $q->where('statut', $statut))
            ->with(FichePointage::RELATIONS)
            ->orderBy('jour')
            ->orderBy('debut_le')
            ->orderBy('id')
            ->limit(2000)
            ->get()
            ->map(fn (Pointage $pointage): array => FichePointage::pour($pointage, $lecteur))
            ->all();

        return response()->json([
            'du' => $du->toDateString(),
            'au' => $au->toDateString(),
            'perimetre' => $perimetre,
            'pointages' => $pointages,
            // Les totaux ne comptent que les pointages actifs.
            'totaux' => FichePointage::totaux($selection),
        ]);
    }

    /**
     * GET /api/pointages/chantiers --- la liste courte des chantiers (numéro
     * et titre), pour celui qui régularise un pointage sans voir les chantiers.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function chantiers(Request $request): JsonResponse
    {
        abort_unless(GestionPointages::peutCorriger($request->user()), 403);

        return response()->json([
            'chantiers' => Chantier::query()
                ->whereNotIn('statut', GestionPointages::CHANTIERS_FERMES)
                ->orderBy('numero')
                ->orderBy('id')
                ->limit(1000)
                ->get(['id', 'numero', 'titre'])
                ->map(fn (Chantier $chantier): array => ['id' => $chantier->getKey(), 'numero' => $chantier->numero, 'titre' => $chantier->titre])
                ->all(),
        ]);
    }

    /**
     * POST /api/pointages --- enregistre un pointage.
     *
     * Corps : `intervention_id` ou `chantier_id`, `jour`, `debut` et `fin`
     * (HH:MM, heure de Paris), `pause_minutes`, `note`, et, pour celui qui
     * régularise pour quelqu'un d'autre, `utilisateur_id`.
     *
     * @param Request $request
     * @param GestionPointages $pointages
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function store(Request $request, GestionPointages $pointages): JsonResponse
    {
        $auteur = $request->user();
        abort_unless($auteur->can('pointages.creer'), 403);
        $donnees = $request->validate([
            'utilisateur_id' => ['sometimes', 'nullable', 'integer'],
            'intervention_id' => ['sometimes', 'nullable', 'integer'],
            'chantier_id' => ['sometimes', 'nullable', 'integer'],
            'jour' => ['required', 'date_format:Y-m-d'],
            'debut' => ['required', self::HEURE],
            'fin' => ['required', self::HEURE],
            'pause_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:600'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $personne = $auteur;
        if (($donnees['utilisateur_id'] ?? null) !== null && (int) $donnees['utilisateur_id'] !== (int) $auteur->getKey()) {
            abort_unless(GestionPointages::peutCorriger($auteur), 403, 'Vous ne pointez que pour vous-même.');
            $personne = User::query()->where('tenant_id', $auteur->tenant_id)->find($donnees['utilisateur_id']);
            if ($personne === null) {
                throw ValidationException::withMessages(['utilisateur_id' => 'Cette personne ne fait pas partie de l\'entreprise.']);
            }
        }

        $pointage = $pointages->pointer($personne, $donnees, $auteur);

        return response()->json(FichePointage::pour($pointage->refresh()->load(FichePointage::RELATIONS), $auteur), 201);
    }

    /**
     * GET /api/pointages/{pointage}
     *
     * @param Request $request
     * @param int $pointage
     * @return JsonResponse
     */
    public function show(Request $request, int $pointage): JsonResponse
    {
        return response()->json(FichePointage::pour($this->trouver($request, $pointage), $request->user()));
    }

    /**
     * POST /api/pointages/{pointage}/corriger --- un nouveau pointage remplace
     * celui-ci. Corps : `motif` (obligatoire), et seulement ce qui change.
     *
     * @param Request $request
     * @param int $pointage
     * @param GestionPointages $pointages
     * @return JsonResponse Le nouveau pointage.
     *
     * @throws ValidationException
     */
    public function corriger(Request $request, int $pointage, GestionPointages $pointages): JsonResponse
    {
        $auteur = $request->user();
        $ancien = $this->trouver($request, $pointage);
        abort_unless(GestionPointages::peutCorriger($auteur), 403);
        $donnees = $request->validate([
            'motif' => ['sometimes', 'nullable', 'string', 'max:500'],
            'intervention_id' => ['sometimes', 'nullable', 'integer'],
            'chantier_id' => ['sometimes', 'nullable', 'integer'],
            'jour' => ['sometimes', 'date_format:Y-m-d'],
            'debut' => ['sometimes', self::HEURE],
            'fin' => ['sometimes', self::HEURE],
            'pause_minutes' => ['sometimes', 'integer', 'min:0', 'max:600'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $nouveau = $pointages->corriger($ancien, $donnees, $donnees['motif'] ?? null, $auteur);

        return response()->json(FichePointage::pour($nouveau->refresh()->load(FichePointage::RELATIONS), $auteur), 201);
    }

    /**
     * POST /api/pointages/{pointage}/annuler --- corps : `motif`.
     *
     * @param Request $request
     * @param int $pointage
     * @param GestionPointages $pointages
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function annuler(Request $request, int $pointage, GestionPointages $pointages): JsonResponse
    {
        $trouve = $this->trouver($request, $pointage);
        $donnees = $request->validate(['motif' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $pointages->annuler($trouve, $donnees['motif'] ?? null, $request->user());

        return response()->json(FichePointage::pour($trouve->refresh()->load(FichePointage::RELATIONS), $request->user()));
    }

    /**
     * Un pointage que le lecteur a le droit de voir ; sinon, il n'existe pas pour lui.
     *
     * @param Request $request
     * @param int $id
     * @return Pointage
     */
    private function trouver(Request $request, int $id): Pointage
    {
        abort_unless($request->user()->can('pointages.voir'), 403);

        return GestionPointages::visibles($request->user())->with(FichePointage::RELATIONS)->findOrFail($id);
    }
}
