<?php

namespace App\Http\Controllers;

use App\Services\Devis\AccesDevis;
use App\Services\Devis\AutomatisationsDevis;
use App\Services\Devis\ChangementStatutDevis;
use App\Services\Devis\StatutsDevis;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;

/**
 * Noter une relance faite auprès du client (tâche 3.7, lot A).
 *
 * L'application ne relance jamais le client elle-même : le commercial
 * relance (téléphone, e-mail, visite), puis le note ici. Le devis passe à
 * « Relance 1 », puis à « Relance 2 ». Après deux relances, il n'y a pas de
 * troisième statut : il reste à appeler le client ou à clore l'affaire.
 */
class RelanceDevisController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [
            new Middleware('can:devis.changer_statut_manuel'),
        ];
    }

    /**
     * POST /api/devis/{devis}/relancer
     *
     * Corps : `note` (facultatif, 500 caractères au plus) --- comment la
     * relance a été faite ; gardée dans le journal.
     *
     * @param Request $request
     * @param ChangementStatutDevis $changement
     * @param int $devis
     * @return JsonResponse
     *
     * @throws ValidationException Si le devis ne peut pas (ou plus) être relancé.
     */
    public function store(Request $request, ChangementStatutDevis $changement, int $devis): JsonResponse
    {
        $fiche = AccesDevis::visibles($request->user())->findOrFail($devis);
        $donnees = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        $statut = (string) $fiche->statut;
        $vers = AutomatisationsDevis::RELANCE_SUIVANTE[$statut] ?? null;

        if ($vers === null) {
            throw ValidationException::withMessages([
                'statut' => $statut === 'relance_2'
                    ? 'Deux relances sont déjà notées sur ce devis. Appelez le client, ou clôturez l\'affaire.'
                    : sprintf('Un devis « %s » ne se relance pas.', StatutsDevis::libelle($statut)),
            ]);
        }

        $client = $fiche->client()->first();
        $bloquee = $client !== null && $client->prospectionBloquee(AutomatisationsDevis::affaireDe($fiche)?->contact);

        $changement->appliquer($fiche, $vers, $request->user(), ['motif' => $donnees['note'] ?? null]);
        $fiche->refresh();

        return response()->json(array_merge($fiche->toArray(), [
            'statut_libelle' => StatutsDevis::libelle((string) $fiche->statut),
            'macro_etat' => StatutsDevis::macroEtat((string) $fiche->statut),
            'avertissement' => $bloquee
                ? 'Ce client (ou son contact) a demandé à ne plus être démarché : vérifiez que cette relance répond bien à sa demande de devis.'
                : null,
        ], AutomatisationsDevis::pour($fiche)));
    }
}
