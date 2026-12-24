<?php

namespace App\Http\Controllers;

use App\Models\Chantier;
use App\Services\Factures\FicheFacture;
use App\Services\Factures\LiberationRetenue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * La libération de la retenue de garantie d'un chantier (tâche 3.15, lot A) :
 * libération à la main, annulation de cette libération, opposition du client.
 *
 * Tout demande la permission factures.modifier (Direction, Administratif).
 * Chaque route rend le chantier et l'état de sa retenue.
 */
class RetenueGarantieController extends Controller
{
    public function __construct(private readonly LiberationRetenue $liberation)
    {
    }

    /**
     * POST /api/chantiers/{chantier}/retenue-garantie/liberer --- libère la
     * retenue avant l'échéance légale. Corps facultatif : `date` (aujourd'hui par défaut).
     *
     * @param Request $request
     * @param int $chantier
     * @return JsonResponse
     */
    public function liberer(Request $request, int $chantier): JsonResponse
    {
        $trouve = $this->chantier($request, $chantier);
        $donnees = $request->validate(['date' => ['sometimes', 'nullable', 'date_format:Y-m-d']]);

        return $this->rendre($request, $this->liberation->liberer($trouve, $donnees['date'] ?? null, $request->user()));
    }

    /**
     * POST /api/chantiers/{chantier}/retenue-garantie/liberer/annuler ---
     * annule une libération faite à la main. Corps : `motif`.
     *
     * @param Request $request
     * @param int $chantier
     * @return JsonResponse
     */
    public function annulerLiberation(Request $request, int $chantier): JsonResponse
    {
        $trouve = $this->chantier($request, $chantier);
        $donnees = $request->validate(['motif' => ['required', 'string', 'max:1000']]);

        return $this->rendre($request, $this->liberation->annulerLiberation($trouve, $donnees['motif'], $request->user()));
    }

    /**
     * POST /api/chantiers/{chantier}/retenue-garantie/opposition --- note
     * l'opposition du client à la libération. Corps : `motif`.
     *
     * @param Request $request
     * @param int $chantier
     * @return JsonResponse
     */
    public function opposition(Request $request, int $chantier): JsonResponse
    {
        $trouve = $this->chantier($request, $chantier);
        $donnees = $request->validate(['motif' => ['required', 'string', 'max:1000']]);

        return $this->rendre($request, $this->liberation->opposer($trouve, $donnees['motif'], $request->user()));
    }

    /**
     * POST /api/chantiers/{chantier}/retenue-garantie/opposition/lever --- lève l'opposition.
     *
     * @param Request $request
     * @param int $chantier
     * @return JsonResponse
     */
    public function leverOpposition(Request $request, int $chantier): JsonResponse
    {
        $trouve = $this->chantier($request, $chantier);

        return $this->rendre($request, $this->liberation->leverOpposition($trouve, $request->user()));
    }

    /**
     * @param Request $request
     * @param int $chantier
     * @return Chantier
     */
    private function chantier(Request $request, int $chantier): Chantier
    {
        abort_unless($request->user()->can('factures.modifier'), 403);

        return Chantier::query()->findOrFail($chantier);
    }

    /**
     * @param Request $request
     * @param Chantier $chantier
     * @return JsonResponse
     */
    private function rendre(Request $request, Chantier $chantier): JsonResponse
    {
        return response()->json([
            'chantier' => ['id' => $chantier->getKey(), 'numero' => $chantier->numero, 'titre' => $chantier->titre],
            'retenue' => FicheFacture::duChantier($chantier, $request->user())['retenue'] ?? null,
        ]);
    }
}
