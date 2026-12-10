<?php

namespace App\Http\Controllers;

use App\Services\Devis\AccesDevis;
use App\Services\Devis\EnvoiSuivi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;

/**
 * Suivi des envois d'un devis (lot 3.7-B1, règles du 10 décembre 2026).
 *
 *  - Lire le suivi : permission devis.voir, sur un devis visible.
 *  - Renvoyer le devis : permission devis.envoyer. Un nouveau lien est créé,
 *    les anciens sont annulés ; le document figé ne change pas.
 */
class DevisSuiviController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [
            new Middleware('can:devis.voir', only: ['show']),
            new Middleware('can:devis.envoyer', only: ['renvoyer']),
        ];
    }

    /**
     * GET /api/devis/{devis}/suivi --- les envois et leurs événements.
     *
     * @param Request $request
     * @param int $devis
     * @return JsonResponse
     */
    public function show(Request $request, int $devis): JsonResponse
    {
        $fiche = AccesDevis::visibles($request->user())->findOrFail($devis);

        return response()->json(['suivi' => EnvoiSuivi::chronologie($fiche)]);
    }

    /**
     * POST /api/devis/{devis}/renvoyer --- nouveau lien, avec ou sans e-mail.
     *
     * @param Request $request
     * @param int $devis
     * @return JsonResponse
     *
     * @throws ValidationException Si le devis n'est pas en attente de réponse, ou n'a pas de document figé.
     */
    public function renvoyer(Request $request, int $devis): JsonResponse
    {
        $fiche = AccesDevis::visibles($request->user())->findOrFail($devis);
        if (! in_array((string) $fiche->statut, EnvoiSuivi::STATUTS_LISIBLES, true)) {
            throw ValidationException::withMessages([
                'statut' => 'Seul un devis déjà envoyé, et encore en cours ou accepté, peut être renvoyé.',
            ]);
        }

        $donnees = $request->validate([
            'par_email' => ['sometimes', 'boolean'],
            'destinataire_email' => ['sometimes', 'nullable', 'email:rfc', 'max:255'],
        ]);
        [$destinataire, $parEmail] = EnvoiSuivi::destinataire($fiche, $donnees);

        return response()->json([
            'envoi_suivi' => app(EnvoiSuivi::class)->renvoyer($fiche, $destinataire, $parEmail, $request->user()),
        ]);
    }
}
