<?php

namespace App\Http\Controllers;

use App\Models\Chantier;
use App\Models\Facture;
use App\Services\Factures\FicheFacture;
use App\Services\Factures\GestionFactures;
use App\Services\Planning\GestionPlanning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Les factures (tâche 3.14, lot A, règles du 21 décembre 2026).
 *
 * Permissions : factures.voir, .creer, .modifier et .supprimer (un
 * brouillon), .valider (valider un brouillon, émettre un avoir).
 */
class FactureController extends Controller
{
    /**
     * GET /api/factures --- les factures de l'entreprise, les plus récentes d'abord.
     * Filtres : `statut`, `type`, `chantier_id`, `en_retard` (1), `reglements_a_saisir` (1), `litige` (0 ou 1).
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('factures.voir'), 403);
        $filtres = $request->validate([
            'statut' => ['sometimes', Rule::in(array_keys(Facture::STATUTS))],
            'type' => ['sometimes', Rule::in(array_keys(Facture::TYPES))],
            'chantier_id' => ['sometimes', 'integer'],
            'en_retard' => ['sometimes', 'boolean'],
            // Lot B : les factures qui ont reçu un rappel de règlement ; les factures en litige.
            'reglements_a_saisir' => ['sometimes', 'boolean'],
            'litige' => ['sometimes', 'boolean'],
        ]);
        $requete = Facture::query()->with(FicheFacture::RELATIONS);
        foreach (['statut', 'type', 'chantier_id'] as $champ) {
            if (isset($filtres[$champ])) {
                $requete->where($champ, $filtres[$champ]);
            }
        }
        if (filter_var($filtres['en_retard'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            // Tâche 3.15, lot A : le retard dépend de la libération de la retenue. La base écarte ce qui
            // ne peut pas être en retard ; le calcul de la fiche tranche (voir `liste`).
            $requete->where('statut', Facture::EMISE)->where('type', '<>', Facture::AVOIR)
                ->whereNotNull('echeance_le')
                ->whereRaw('total_ttc - montant_regle > 0');
        }

        if (filter_var($filtres['reglements_a_saisir'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $requete->where('statut', Facture::EMISE)->where('type', '<>', Facture::AVOIR)->where('rappel_niveau', '>=', 1);
        }
        if (isset($filtres['litige'])) {
            $requete->where('litige', filter_var($filtres['litige'], FILTER_VALIDATE_BOOLEAN));
        }

        return response()->json(['data' => $this->liste($request, $requete, filter_var($filtres['en_retard'] ?? false, FILTER_VALIDATE_BOOLEAN))]);
    }

    /**
     * GET /api/chantiers/{chantier}/factures --- les factures d'un chantier, et ce qui reste à facturer.
     *
     * @param Request $request
     * @param int $chantier
     * @return JsonResponse
     */
    public function duChantier(Request $request, int $chantier): JsonResponse
    {
        abort_unless($request->user()->can('factures.voir'), 403);
        $trouve = Chantier::query()->findOrFail($chantier);

        return response()->json([
            'chantier' => ['id' => $trouve->getKey(), 'numero' => $trouve->numero, 'titre' => $trouve->titre],
            'resume' => FicheFacture::duChantier($trouve, $request->user()),
            'data' => $this->liste($request, Facture::query()->with(FicheFacture::RELATIONS)->where('chantier_id', $trouve->getKey())),
        ]);
    }

    /**
     * POST /api/chantiers/{chantier}/factures --- prépare une facture, en brouillon.
     * Corps : `type` (acompte ou situation), `situation_id` pour une facture de situation, `notes`.
     *
     * @param Request $request
     * @param int $chantier
     * @param GestionFactures $factures
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function store(Request $request, int $chantier, GestionFactures $factures): JsonResponse
    {
        abort_unless($request->user()->can('factures.creer'), 403);
        $trouve = Chantier::query()->findOrFail($chantier);
        $donnees = $request->validate([
            'type' => ['required', Rule::in([Facture::ACOMPTE, Facture::SITUATION])],
            'situation_id' => ['required_if:type,' . Facture::SITUATION, 'nullable', 'integer'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $facture = $donnees['type'] === Facture::ACOMPTE
            ? $factures->creerAcompte($trouve, $donnees, $request->user())
            : $factures->creerSituation($trouve, (int) $donnees['situation_id'], $donnees, $request->user());

        return $this->rendre($request, $facture, 201);
    }

    /**
     * GET /api/factures/{facture}
     *
     * @param Request $request
     * @param int $facture
     * @return JsonResponse
     */
    public function show(Request $request, int $facture): JsonResponse
    {
        return response()->json(FicheFacture::pour($this->trouver($request, $facture, 'voir'), $request->user()));
    }

    /**
     * PUT /api/factures/{facture} --- modifie un brouillon : ses `notes`. Ses montants sont refaits.
     *
     * @param Request $request
     * @param int $facture
     * @param GestionFactures $factures
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function update(Request $request, int $facture, GestionFactures $factures): JsonResponse
    {
        $trouvee = $this->trouver($request, $facture, 'modifier');
        $donnees = $request->validate(['notes' => ['sometimes', 'nullable', 'string', 'max:2000']]);
        $factures->modifier($trouvee, $donnees, $request->user());

        return $this->rendre($request, $trouvee);
    }

    /**
     * DELETE /api/factures/{facture} --- supprime un brouillon.
     *
     * @param Request $request
     * @param int $facture
     * @param GestionFactures $factures
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function destroy(Request $request, int $facture, GestionFactures $factures): JsonResponse
    {
        $factures->supprimer($this->trouver($request, $facture, 'supprimer'), $request->user());

        return response()->json(null, 204);
    }

    /**
     * POST /api/factures/{facture}/valider --- donne le numéro et fige la facture.
     * Corps facultatif : `date_facture` (aujourd'hui par défaut), `echeance_le`
     * (par défaut : les conditions de règlement de l'entreprise).
     *
     * @param Request $request
     * @param int $facture
     * @param GestionFactures $factures
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function valider(Request $request, int $facture, GestionFactures $factures): JsonResponse
    {
        $trouvee = $this->trouver($request, $facture, 'valider');
        $donnees = $request->validate([
            'date_facture' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'echeance_le' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);
        $factures->valider($trouvee, $donnees, $request->user());

        return $this->rendre($request, $trouvee);
    }

    /**
     * POST /api/factures/{facture}/avoir --- annule une facture émise par un
     * avoir. Corps : `motif` (obligatoire). Rend l'avoir.
     *
     * @param Request $request
     * @param int $facture
     * @param GestionFactures $factures
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function avoir(Request $request, int $facture, GestionFactures $factures): JsonResponse
    {
        $trouvee = $this->trouver($request, $facture, 'valider');
        $donnees = $request->validate(['motif' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $avoir = $factures->avoir($trouvee, $donnees['motif'] ?? null, $request->user());

        return $this->rendre($request, $avoir, 201);
    }

    /**
     * @param Request $request
     * @param \Illuminate\Database\Eloquent\Builder<Facture> $requete
     * @param bool $enRetard Ne garder que les factures en retard.
     * @return list<array<string, mixed>>
     */
    private function liste(Request $request, $requete, bool $enRetard = false): array
    {
        $lecteur = $request->user();

        return $requete
            ->orderByRaw('date_facture IS NULL DESC')
            ->orderByDesc('date_facture')
            ->orderByDesc('id')
            ->limit(500)
            ->get()
            ->filter(fn (Facture $facture): bool => ! $enRetard || FicheFacture::enRetard($facture))
            ->values()
            ->map(fn (Facture $facture): array => FicheFacture::pour($facture, $lecteur))
            ->all();
    }

    /**
     * @param Request $request
     * @param int $id
     * @param string $droit voir, modifier, supprimer ou valider
     * @return Facture
     */
    private function trouver(Request $request, int $id, string $droit): Facture
    {
        abort_unless($request->user()->can("factures.{$droit}"), 403);

        return Facture::query()->with(FicheFacture::RELATIONS)->findOrFail($id);
    }

    /**
     * @param Request $request
     * @param Facture $facture
     * @param int $code
     * @return JsonResponse
     */
    private function rendre(Request $request, Facture $facture, int $code = 200): JsonResponse
    {
        return response()->json(FicheFacture::pour($facture->refresh()->load(FicheFacture::RELATIONS), $request->user()), $code);
    }
}
