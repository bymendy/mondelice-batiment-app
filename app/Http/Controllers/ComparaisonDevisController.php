<?php

namespace App\Http\Controllers;

use App\Services\Devis\AccesDevis;
use App\Services\Devis\ComparaisonDevis;
use App\Services\Devis\VersionsDevis;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;

/**
 * Comparatif entre deux versions d'un même devis (lot V2). Permission :
 * devis.voir ; les deux versions doivent être visibles de l'utilisateur.
 */
class ComparaisonDevisController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [new Middleware('can:devis.voir')];
    }

    /**
     * @param Request $request
     * @param int $devis Version de départ.
     * @param int $autre Version comparée.
     * @param ComparaisonDevis $service
     * @return JsonResponse
     *
     * @throws ValidationException Si les deux devis ne sont pas deux versions du même devis.
     */
    public function show(Request $request, int $devis, int $autre, ComparaisonDevis $service): JsonResponse
    {
        $de = AccesDevis::visibles($request->user())->findOrFail($devis);
        $vers = AccesDevis::visibles($request->user())->findOrFail($autre);

        if ($de->getKey() === $vers->getKey()) {
            throw ValidationException::withMessages(['autre' => 'Choisissez deux versions différentes.']);
        }
        if ($de->devis_parent_id !== null || $vers->devis_parent_id !== null
            || VersionsDevis::racine($de) !== VersionsDevis::racine($vers)) {
            throw ValidationException::withMessages(['autre' => 'Ces deux devis ne sont pas deux versions du même devis.']);
        }

        return response()->json($service->comparer($de, $vers, $request->user()));
    }
}
