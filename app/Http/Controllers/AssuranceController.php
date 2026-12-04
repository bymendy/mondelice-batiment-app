<?php

namespace App\Http\Controllers;

use App\Models\Assurance;
use App\Services\Entreprise\ProfilEntreprise;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;

/**
 * Assurances de l'entreprise (lot P1) : décennale, responsabilité civile.
 * Réservé à `parametres.gerer` (Direction, Administratif). La lecture passe
 * par GET /api/entreprise. La suppression est un archivage ; chaque
 * écriture est journalisée.
 */
class AssuranceController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [new Middleware('can:parametres.gerer')];
    }

    /**
     * POST /api/entreprise/assurances
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function store(Request $request): JsonResponse
    {
        $assurance = Assurance::create($this->valider($request, true));
        $this->journaliser($request, $assurance, 'assurance_creee', 'ajoutée');

        return response()->json(ProfilEntreprise::assurance($assurance), 201);
    }

    /**
     * PUT /api/entreprise/assurances/{assurance}
     *
     * @param Request $request
     * @param int $assurance
     * @return JsonResponse
     */
    public function update(Request $request, int $assurance): JsonResponse
    {
        $fiche = Assurance::query()->findOrFail($assurance);
        $fiche->fill($this->valider($request, false));
        $modifies = array_keys($fiche->getDirty());
        $fiche->save();

        if ($modifies !== []) {
            $this->journaliser($request, $fiche, 'assurance_modifiee', 'modifiée', $modifies);
        }

        return response()->json(ProfilEntreprise::assurance($fiche));
    }

    /**
     * DELETE /api/entreprise/assurances/{assurance}
     *
     * @param Request $request
     * @param int $assurance
     * @return Response
     */
    public function destroy(Request $request, int $assurance): Response
    {
        $fiche = Assurance::query()->findOrFail($assurance);
        $fiche->delete();
        $this->journaliser($request, $fiche, 'assurance_archivee', 'archivée');

        return response()->noContent();
    }

    /**
     * @param Request $request
     * @param bool $creation À la création, type, assureur et numéro de contrat sont obligatoires.
     * @return array<string, mixed>
     */
    private function valider(Request $request, bool $creation): array
    {
        $exige = $creation ? 'required' : 'sometimes';

        return $request->validate([
            'type' => [$exige, Rule::in(Assurance::TYPES)],
            'assureur' => [$exige, 'string', 'max:200'],
            'numero_contrat' => [$exige, 'string', 'max:80'],
            'activites' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'zone' => ['sometimes', 'nullable', 'string', 'max:255'],
            'date_fin' => ['sometimes', 'nullable', 'date'],
        ]);
    }

    /**
     * @param Request $request
     * @param Assurance $assurance
     * @param string $evenement
     * @param string $verbe
     * @param list<string> $champs
     * @return void
     */
    private function journaliser(Request $request, Assurance $assurance, string $evenement, string $verbe, array $champs = []): void
    {
        activity()
            ->performedOn($assurance)
            ->causedBy($request->user())
            ->event($evenement)
            ->withProperties(array_filter([
                'type' => $assurance->type,
                'assureur' => $assurance->assureur,
                'numero_contrat' => $assurance->numero_contrat,
                'champs' => $champs ?: null,
            ], fn ($valeur): bool => $valeur !== null))
            ->log(sprintf('Assurance %s (%s) %s.', ProfilEntreprise::libelleAssurance($assurance->type), $assurance->assureur, $verbe));
    }
}
