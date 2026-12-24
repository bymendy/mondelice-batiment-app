<?php

namespace App\Http\Controllers;

use App\Models\Facture;
use App\Models\Paiement;
use App\Services\Factures\FicheFacture;
use App\Services\Factures\GestionReglements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Le règlement des factures (tâche 3.14, lot B, règles du 23 décembre 2026) :
 * paiements et litige. Tout demande la permission factures.modifier
 * (Direction et Administratif). Chaque route rend la fiche de la facture.
 */
class ReglementController extends Controller
{
    /**
     * POST /api/factures/{facture}/paiements --- enregistre un paiement reçu.
     * Corps : `montant`, `mode` (virement, cheque, carte, especes), et au choix
     * `date_paiement` (aujourd'hui par défaut), `reference`, `notes`.
     *
     * @param Request $request
     * @param int $facture
     * @param GestionReglements $reglements
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function payer(Request $request, int $facture, GestionReglements $reglements): JsonResponse
    {
        $trouvee = $this->trouver($request, $facture);
        $donnees = $request->validate([
            'montant' => ['required', 'numeric', 'between:0.01,9999999999.99'],
            'mode' => ['required', Rule::in(array_keys(Paiement::MODES))],
            'date_paiement' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:100'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $reglements->enregistrer($trouvee, $donnees, $request->user());

        return $this->rendre($request, $trouvee, 201);
    }

    /**
     * POST /api/paiements/{paiement}/annuler --- annule un paiement saisi par
     * erreur. Corps : `motif` (obligatoire). Le paiement reste visible.
     *
     * @param Request $request
     * @param int $paiement
     * @param GestionReglements $reglements
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function annulerPaiement(Request $request, int $paiement, GestionReglements $reglements): JsonResponse
    {
        abort_unless($request->user()->can('factures.modifier'), 403);
        $trouve = Paiement::query()->findOrFail($paiement);
        $donnees = $request->validate(['motif' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $facture = $reglements->annuler($trouve, $donnees['motif'] ?? null, $request->user());

        return $this->rendre($request, $facture);
    }

    /**
     * POST /api/factures/{facture}/litige --- marque la facture « en litige ».
     * Corps : `motif` (obligatoire). Les rappels de règlement sont suspendus.
     *
     * @param Request $request
     * @param int $facture
     * @param GestionReglements $reglements
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function litige(Request $request, int $facture, GestionReglements $reglements): JsonResponse
    {
        $trouvee = $this->trouver($request, $facture);
        $donnees = $request->validate(['motif' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $reglements->signalerLitige($trouvee, $donnees['motif'] ?? null, $request->user());

        return $this->rendre($request, $trouvee);
    }

    /**
     * POST /api/factures/{facture}/litige/lever --- lève le litige ; les rappels reprennent.
     *
     * @param Request $request
     * @param int $facture
     * @param GestionReglements $reglements
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function leverLitige(Request $request, int $facture, GestionReglements $reglements): JsonResponse
    {
        $trouvee = $this->trouver($request, $facture);
        $reglements->leverLitige($trouvee, $request->user());

        return $this->rendre($request, $trouvee);
    }

    /**
     * @param Request $request
     * @param int $id
     * @return Facture
     */
    private function trouver(Request $request, int $id): Facture
    {
        abort_unless($request->user()->can('factures.modifier'), 403);

        return Facture::query()->findOrFail($id);
    }

    /**
     * @param Request $request
     * @param Facture $facture
     * @param int $code
     * @return JsonResponse
     */
    private function rendre(Request $request, Facture $facture, int $code = 200): JsonResponse
    {
        $fraiche = Facture::query()->with(FicheFacture::RELATIONS)->findOrFail($facture->getKey());

        return response()->json(FicheFacture::pour($fraiche, $request->user()), $code);
    }

    /**
     * PUT /api/chantiers/{chantier}/retenue-garantie --- la forme de la
     * garantie sur un chantier (lot C) : `forme` (retenue ou caution), et
     * `caution_reference` pour une caution. Avec une caution, les factures
     * suivantes ne retiennent plus rien.
     *
     * @param Request $request
     * @param int $chantier
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function formeRetenue(Request $request, int $chantier): JsonResponse
    {
        abort_unless($request->user()->can('factures.modifier'), 403);
        $trouve = \App\Models\Chantier::query()->findOrFail($chantier);
        $donnees = $request->validate([
            'forme' => ['required', Rule::in(['retenue', 'caution'])],
            'caution_reference' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);
        $reference = $donnees['forme'] === 'caution' ? trim((string) ($donnees['caution_reference'] ?? '')) : '';
        if ($donnees['forme'] === 'caution' && $reference === '') {
            throw ValidationException::withMessages(['caution_reference' => 'Indiquez la référence de la caution bancaire (banque et numéro).']);
        }

        $trouve->forceFill(['retenue_forme' => $donnees['forme'], 'caution_reference' => $reference === '' ? null : $reference]);
        if ($trouve->isDirty()) {
            // Tâche 3.15, lot A : une caution libère ce qui était retenu ; le retour à la retenue annule cette libération.
            \App\Services\Factures\LiberationRetenue::suivreForme($trouve, $request->user());
            $trouve->save();
            activity()
                ->performedOn($trouve)
                ->causedBy($request->user())
                ->event('retenue_forme')
                ->withProperties(['forme' => $donnees['forme'], 'caution_reference' => $trouve->caution_reference])
                ->log(sprintf('Chantier %s : %s.', $trouve->numero, $donnees['forme'] === 'caution' ? 'retenue de garantie remplacée par une caution' : 'retour à la retenue de garantie'));
        }

        return response()->json([
            'chantier' => ['id' => $trouve->getKey(), 'numero' => $trouve->numero, 'titre' => $trouve->titre],
            'retenue' => FicheFacture::duChantier($trouve, $request->user())['retenue'] ?? null,
        ]);
    }
}
