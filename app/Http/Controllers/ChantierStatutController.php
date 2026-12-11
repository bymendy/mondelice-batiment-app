<?php

namespace App\Http\Controllers;

use App\Models\Chantier;
use App\Services\Chantiers\ChangementStatutChantier;
use App\Services\Chantiers\FicheChantier;
use App\Services\Chantiers\StatutsChantier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Statuts d'un chantier (tâche 3.8, lot C2, règles du 11 décembre 2026).
 *
 * Permission : chantiers.modifier (Direction et Conducteur de travaux),
 * comme le dit la matrice des droits. Annuler et clore demandent en plus un
 * motif ou une confirmation, et tout est journalisé.
 */
class ChantierStatutController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [new Middleware('can:chantiers.modifier')];
    }

    /**
     * POST /api/chantiers/{chantier}/statut --- change le statut.
     *
     * Corps : `statut` (obligatoire), `motif`, `confirmation`, et pour la
     * réception : `date_reception`, `reserves` (vrai ou faux), `reserves_texte`.
     *
     * Réponses : 422 si le passage est interdit, ou si une condition ou un
     * motif manque ; 409 (motif `confirmation_requise`) si la confirmation manque.
     *
     * @param Request $request
     * @param ChangementStatutChantier $changement
     * @param int $chantier
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function changer(Request $request, ChangementStatutChantier $changement, int $chantier): JsonResponse
    {
        $fiche = Chantier::query()->findOrFail($chantier);
        $donnees = $request->validate([
            'statut' => ['required', 'string', Rule::in(array_keys(StatutsChantier::LIBELLES))],
            'motif' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'confirmation' => ['sometimes', 'boolean'],
            'date_reception' => ['sometimes', 'nullable', 'date'],
            'reserves' => ['sometimes', 'nullable', 'boolean'],
            'reserves_texte' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);
        foreach (['confirmation', 'reserves'] as $champ) {
            if (isset($donnees[$champ])) {
                $donnees[$champ] = filter_var($donnees[$champ], FILTER_VALIDATE_BOOLEAN);
            }
        }

        $changement->appliquer($fiche, $donnees['statut'], $request->user(), $donnees);

        return response()->json(FicheChantier::pour($fiche->refresh(), $request->user()));
    }

    /**
     * POST /api/chantiers/{chantier}/reserves/levee --- note la levée des
     * réserves. Le statut ne change pas.
     *
     * @param Request $request
     * @param ChangementStatutChantier $changement
     * @param int $chantier
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function leverReserves(Request $request, ChangementStatutChantier $changement, int $chantier): JsonResponse
    {
        $fiche = Chantier::query()->findOrFail($chantier);
        $donnees = $request->validate(['date' => ['sometimes', 'nullable', 'date']]);

        $changement->leverReserves($fiche, $donnees['date'] ?? null, $request->user());

        return response()->json(FicheChantier::pour($fiche->refresh(), $request->user()));
    }
}
