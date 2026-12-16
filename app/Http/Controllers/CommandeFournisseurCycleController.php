<?php

namespace App\Http\Controllers;

use App\Models\CommandeFournisseur;
use App\Services\Achats\CycleCommande;
use App\Services\Achats\FicheCommande;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Statuts et réceptions d'une commande fournisseur (tâche 3.10, lot A2,
 * règles du 16 décembre 2026).
 *
 * Permission : commandes_fournisseur.modifier (Direction et Conducteur de
 * travaux), comme le dit la matrice des droits. Chaque route répond par la
 * fiche complète de la commande. Les règles sont dans CycleCommande.
 */
class CommandeFournisseurCycleController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [new Middleware('can:commandes_fournisseur.modifier')];
    }

    /**
     * POST /api/commandes-fournisseur/{commande}/commander --- Brouillon → Commandée.
     *
     * @param Request $request
     * @param CycleCommande $cycle
     * @param int $commande
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function commander(Request $request, CycleCommande $cycle, int $commande): JsonResponse
    {
        $fiche = CommandeFournisseur::query()->findOrFail($commande);
        $cycle->commander($fiche, $request->user());

        return $this->reponse($fiche);
    }

    /**
     * POST /api/commandes-fournisseur/{commande}/rouvrir --- Commandée → Brouillon. Corps : `motif`.
     *
     * @param Request $request
     * @param CycleCommande $cycle
     * @param int $commande
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function rouvrir(Request $request, CycleCommande $cycle, int $commande): JsonResponse
    {
        $fiche = CommandeFournisseur::query()->findOrFail($commande);
        $donnees = $request->validate(['motif' => ['sometimes', 'nullable', 'string', 'max:1000']]);
        $cycle->rouvrir($fiche, $donnees['motif'] ?? null, $request->user());

        return $this->reponse($fiche);
    }

    /**
     * POST /api/commandes-fournisseur/{commande}/annuler --- annule la
     * commande. Corps : `motif`, `confirmation`. Sans confirmation : 409.
     *
     * @param Request $request
     * @param CycleCommande $cycle
     * @param int $commande
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function annuler(Request $request, CycleCommande $cycle, int $commande): JsonResponse
    {
        $fiche = CommandeFournisseur::query()->findOrFail($commande);
        $donnees = $request->validate([
            'motif' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'confirmation' => ['sometimes', 'boolean'],
        ]);
        $cycle->annuler($fiche, $donnees['motif'] ?? null, $request->boolean('confirmation'), $request->user());

        return $this->reponse($fiche);
    }

    /**
     * POST /api/commandes-fournisseur/{commande}/receptions --- enregistre une livraison.
     *
     * Corps : `recue_le` (aujourd'hui par défaut), `bon_livraison`, `notes`,
     * et `lignes` : pour chaque ligne livrée, `ligne_id`, `quantite` et
     * `destination` (`chantier`, `stock` ou `hors_stock`). Par défaut : le
     * chantier de la commande ; sans chantier, le stock pour une fourniture
     * de la Base, et `hors_stock` pour une ligne libre.
     *
     * @param Request $request
     * @param CycleCommande $cycle
     * @param int $commande
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function recevoir(Request $request, CycleCommande $cycle, int $commande): JsonResponse
    {
        $fiche = CommandeFournisseur::query()->findOrFail($commande);
        $donnees = $request->validate([
            'recue_le' => ['sometimes', 'nullable', 'date'],
            'bon_livraison' => ['sometimes', 'nullable', 'string', 'max:80'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'lignes' => ['required', 'array', 'min:1', 'max:500'],
            'lignes.*.ligne_id' => ['required', 'integer'],
            'lignes.*.quantite' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'lignes.*.destination' => ['sometimes', 'nullable', Rule::in(\App\Models\ReceptionCommandeLigne::DESTINATIONS)],
        ]);
        $cycle->recevoir($fiche, $donnees, $request->user());

        return $this->reponse($fiche, 201);
    }

    /**
     * POST /api/commandes-fournisseur/{commande}/receptions/{reception}/annuler
     * --- annule une réception. Corps : `motif`.
     *
     * @param Request $request
     * @param CycleCommande $cycle
     * @param int $commande
     * @param int $reception
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function annulerReception(Request $request, CycleCommande $cycle, int $commande, int $reception): JsonResponse
    {
        $fiche = CommandeFournisseur::query()->findOrFail($commande);
        $livraison = $fiche->receptions()->findOrFail($reception);
        $donnees = $request->validate(['motif' => ['sometimes', 'nullable', 'string', 'max:1000']]);
        $cycle->annulerReception($fiche, $livraison, $donnees['motif'] ?? null, $request->user());

        return $this->reponse($fiche);
    }

    /**
     * POST /api/commandes-fournisseur/{commande}/reliquat/solder --- le reste
     * ne sera pas livré. Corps : `motif`.
     *
     * @param Request $request
     * @param CycleCommande $cycle
     * @param int $commande
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function solderReliquat(Request $request, CycleCommande $cycle, int $commande): JsonResponse
    {
        $fiche = CommandeFournisseur::query()->findOrFail($commande);
        $donnees = $request->validate(['motif' => ['sometimes', 'nullable', 'string', 'max:1000']]);
        $cycle->solderReliquat($fiche, $donnees['motif'] ?? null, $request->user());

        return $this->reponse($fiche);
    }

    /**
     * @param CommandeFournisseur $commande
     * @param int $code
     * @return JsonResponse
     */
    private function reponse(CommandeFournisseur $commande, int $code = 200): JsonResponse
    {
        return response()->json(FicheCommande::pour($commande->refresh(), request()->user()), $code);
    }
}
