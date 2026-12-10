<?php

namespace App\Http\Controllers;

use App\Models\EnvoiDocument;
use App\Services\Devis\AccesDevis;
use App\Services\Devis\ControlesAvantEnvoi;
use App\Services\Pdf\ArchiveDevis;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Contrôles avant envoi et documents figés d'un devis (lot P4, règles du
 * 10 décembre 2026).
 *
 * Permission : devis.voir, sur un devis visible de l'utilisateur. Ces deux
 * routes ne font que lire.
 */
class DevisControlesController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [new Middleware('can:devis.voir')];
    }

    /**
     * GET /api/devis/{devis}/controles --- ce qui bloque l'envoi, et ce qui
     * demande une confirmation. Les seuils de marge et de remise ne sont pas
     * dans cette liste : ils sont contrôlés au moment de l'envoi.
     *
     * @param Request $request
     * @param int $devis
     * @return JsonResponse
     */
    public function show(Request $request, int $devis): JsonResponse
    {
        $fiche = AccesDevis::visibles($request->user())->findOrFail($devis);
        $controles = app(ControlesAvantEnvoi::class)->pour($fiche, $request->user());

        return response()->json([
            'bloquants' => $controles['bloquants'],
            'avertissements' => $controles['avertissements'],
            'envoi_possible' => $controles['bloquants'] === [],
            'confirmation_requise' => $controles['bloquants'] === [] && $controles['avertissements'] !== [],
        ]);
    }

    /**
     * GET /api/devis/{devis}/envois --- les documents figés du devis, du plus
     * récent au plus ancien.
     *
     * @param Request $request
     * @param int $devis
     * @return JsonResponse
     */
    public function envois(Request $request, int $devis): JsonResponse
    {
        $fiche = AccesDevis::visibles($request->user())->findOrFail($devis);

        return response()->json([
            'envois' => EnvoiDocument::query()->where('devis_id', $fiche->getKey())->orderByDesc('id')->get()
                ->map(fn (EnvoiDocument $envoi): array => ArchiveDevis::resume($envoi))->all(),
        ]);
    }
}
