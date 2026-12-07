<?php

namespace App\Http\Controllers;

use App\Services\Entreprise\LogoEntreprise;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Logo de l'entreprise, imprimé sur ses documents (lot P2).
 *
 *  - Lecture : tout utilisateur connecté de l'entreprise.
 *  - Envoi et suppression : `parametres.gerer` (Direction, Administratif).
 *  - PNG ou JPEG, 2 Mo au plus ; le SVG est refusé. L'image est recréée
 *    avant d'être rangée (voir LogoEntreprise).
 *  - Chaque changement est écrit au journal.
 */
class LogoEntrepriseController extends Controller
{
    /**
     * GET /api/entreprise/logo
     *
     * @return Response
     */
    public function show(): Response
    {
        $logo = LogoEntreprise::lire();
        abort_if($logo === null, 404);

        return response($logo['contenu'], 200, [
            'Content-Type' => $logo['mime'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * POST /api/entreprise/logo --- champ « logo » (fichier).
     *
     * @param Request $request
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('parametres.gerer'), 403);

        $request->validate([
            'logo' => ['required', 'file', 'mimes:png,jpg,jpeg', 'max:' . LogoEntreprise::POIDS_MAX_KO],
        ], [
            'logo.required' => 'Choisissez un fichier.',
            'logo.file' => 'Choisissez un fichier.',
            'logo.mimes' => 'Le logo doit être une image PNG ou JPEG (le SVG n\'est pas accepté).',
            'logo.max' => 'Le logo ne doit pas dépasser 2 Mo.',
        ]);

        $resultat = LogoEntreprise::enregistrer($request->file('logo'));

        activity()
            ->causedBy($request->user())
            ->event('logo_entreprise')
            ->withProperties($resultat)
            ->log('Logo de l\'entreprise remplacé.');

        return response()->json($resultat, 201);
    }

    /**
     * DELETE /api/entreprise/logo
     *
     * @param Request $request
     * @return Response
     */
    public function destroy(Request $request): Response
    {
        abort_unless($request->user()->can('parametres.gerer'), 403);

        if (LogoEntreprise::supprimer()) {
            activity()
                ->causedBy($request->user())
                ->event('logo_entreprise')
                ->log('Logo de l\'entreprise supprimé.');
        }

        return response()->noContent();
    }
}
