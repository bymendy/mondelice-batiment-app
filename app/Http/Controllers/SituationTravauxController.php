<?php

namespace App\Http\Controllers;

use App\Models\Chantier;
use App\Models\SituationTravaux;
use App\Services\Situations\FicheSituation;
use App\Services\Situations\GestionSituations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Les situations de travaux (tâche 3.13, règles du 18 décembre 2026).
 *
 * Permissions : situations_travaux.voir, .creer, .modifier (modifier,
 * valider, annuler) et .supprimer (une situation en préparation).
 */
class SituationTravauxController extends Controller
{
    /**
     * GET /api/chantiers/{chantier}/situations --- les situations d'un chantier, sans leurs lignes.
     *
     * @param Request $request
     * @param int $chantier
     * @return JsonResponse
     */
    public function index(Request $request, int $chantier): JsonResponse
    {
        abort_unless($request->user()->can('situations_travaux.voir'), 403);
        $trouve = Chantier::query()->findOrFail($chantier);
        $lecteur = $request->user();

        return response()->json([
            'chantier' => ['id' => $trouve->getKey(), 'numero' => $trouve->numero, 'titre' => $trouve->titre],
            'resume' => FicheSituation::duChantier($trouve, $lecteur),
            'data' => SituationTravaux::query()
                ->with(FicheSituation::RELATIONS)
                ->where('chantier_id', $trouve->getKey())
                ->orderByRaw('numero IS NULL DESC')
                ->orderByDesc('numero')
                ->orderByDesc('id')
                ->get()
                ->map(fn (SituationTravaux $situation): array => FicheSituation::pour($situation, $lecteur, false))
                ->all(),
        ]);
    }

    /**
     * POST /api/chantiers/{chantier}/situations --- ouvre une situation en
     * préparation. Corps : `date_situation` (aujourd'hui par défaut), `notes`.
     *
     * @param Request $request
     * @param int $chantier
     * @param GestionSituations $situations
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function store(Request $request, int $chantier, GestionSituations $situations): JsonResponse
    {
        abort_unless($request->user()->can('situations_travaux.creer'), 403);
        $trouve = Chantier::query()->findOrFail($chantier);
        $donnees = $request->validate([
            'date_situation' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $situation = $situations->creer($trouve, $donnees, $request->user());

        return response()->json(FicheSituation::pour($situation->refresh()->load(FicheSituation::RELATIONS), $request->user()), 201);
    }

    /**
     * GET /api/situations/{situation} --- une situation, avec ses lignes.
     *
     * @param Request $request
     * @param int $situation
     * @return JsonResponse
     */
    public function show(Request $request, int $situation): JsonResponse
    {
        return response()->json(FicheSituation::pour($this->trouver($request, $situation, 'voir'), $request->user()));
    }

    /**
     * PUT /api/situations/{situation} --- modifie une situation en préparation.
     *
     * Corps : `date_situation`, `notes`, et les pourcentages cumulés :
     * `tout` (tout le marché), `lots` ([{lot_id, pourcentage}], lot_id vide
     * pour les lignes sans lot), `lignes` ([{ligne_devis_id, pourcentage}]).
     *
     * @param Request $request
     * @param int $situation
     * @param GestionSituations $situations
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function update(Request $request, int $situation, GestionSituations $situations): JsonResponse
    {
        $trouvee = $this->trouver($request, $situation, 'modifier');
        $pourcentage = ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,2'];
        $donnees = $request->validate([
            'date_situation' => ['sometimes', 'date_format:Y-m-d'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'tout' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'lots' => ['sometimes', 'array', 'max:500'],
            'lots.*.lot_id' => ['present', 'nullable', 'integer'],
            'lots.*.pourcentage' => $pourcentage,
            'lignes' => ['sometimes', 'array', 'max:5000'],
            'lignes.*.ligne_devis_id' => ['required', 'integer', 'distinct'],
            'lignes.*.pourcentage' => $pourcentage,
        ]);
        $situations->modifier($trouvee, $donnees, $request->user());

        return $this->rendre($request, $trouvee);
    }

    /**
     * POST /api/situations/{situation}/valider
     *
     * @param Request $request
     * @param int $situation
     * @param GestionSituations $situations
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function valider(Request $request, int $situation, GestionSituations $situations): JsonResponse
    {
        $trouvee = $this->trouver($request, $situation, 'modifier');
        $situations->valider($trouvee, $request->user());

        return $this->rendre($request, $trouvee);
    }

    /**
     * POST /api/situations/{situation}/annuler --- corps : `motif` (obligatoire).
     *
     * @param Request $request
     * @param int $situation
     * @param GestionSituations $situations
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function annuler(Request $request, int $situation, GestionSituations $situations): JsonResponse
    {
        $trouvee = $this->trouver($request, $situation, 'modifier');
        $donnees = $request->validate(['motif' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $situations->annuler($trouvee, $donnees['motif'] ?? null, $request->user());

        return $this->rendre($request, $trouvee);
    }

    /**
     * DELETE /api/situations/{situation} --- supprime une situation en préparation.
     *
     * @param Request $request
     * @param int $situation
     * @param GestionSituations $situations
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function destroy(Request $request, int $situation, GestionSituations $situations): JsonResponse
    {
        $situations->supprimer($this->trouver($request, $situation, 'supprimer'), $request->user());

        return response()->json(null, 204);
    }

    /**
     * @param Request $request
     * @param int $id
     * @param string $droit voir, modifier ou supprimer
     * @return SituationTravaux
     */
    private function trouver(Request $request, int $id, string $droit): SituationTravaux
    {
        abort_unless($request->user()->can("situations_travaux.{$droit}"), 403);

        return SituationTravaux::query()->with(FicheSituation::RELATIONS)->findOrFail($id);
    }

    /**
     * @param Request $request
     * @param SituationTravaux $situation
     * @return JsonResponse
     */
    private function rendre(Request $request, SituationTravaux $situation): JsonResponse
    {
        return response()->json(FicheSituation::pour($situation->refresh()->load(FicheSituation::RELATIONS), $request->user()));
    }
}
