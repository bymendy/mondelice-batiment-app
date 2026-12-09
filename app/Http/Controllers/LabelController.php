<?php

namespace App\Http\Controllers;

use App\Models\Label;
use App\Services\Entreprise\LabelsEntreprise;
use App\Support\ImageEnvoyee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Labels et certifications de l'entreprise (lot P3a, règles du 8 décembre 2026).
 *
 *  - Lecture : tout utilisateur connecté de l'entreprise.
 *  - Création, modification, visuel, archivage : `parametres.gerer`.
 *  - Trois labels au plus. Le visuel suit les règles du logo.
 *  - Un label expiré n'est plus imprimé ; le profil de l'entreprise le signale.
 *  - Chaque changement est journalisé.
 */
class LabelController extends Controller
{
    /**
     * GET /api/entreprise/labels
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'labels' => LabelsEntreprise::tous()->map(fn (Label $label): array => LabelsEntreprise::fiche($label))->values()->all(),
            'maximum' => Label::MAXIMUM,
            'modifiable' => $request->user()->can('parametres.gerer'),
        ]);
    }

    /**
     * POST /api/entreprise/labels --- nom, numero, date_fin, visuel (fichier, facultatif).
     *
     * @param Request $request
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('parametres.gerer'), 403);
        $donnees = $this->valider($request, true);

        if (Label::query()->count() >= Label::MAXIMUM) {
            throw ValidationException::withMessages([
                'nom' => sprintf('Une entreprise a %d labels au plus : archivez-en un avant d\'en ajouter.', Label::MAXIMUM),
            ]);
        }

        $label = Label::create($donnees);
        if ($request->hasFile('visuel')) {
            LabelsEntreprise::enregistrerVisuel($label, $request->file('visuel'));
        }
        $this->journaliser($request, $label, 'label_cree', 'ajouté');

        return response()->json(LabelsEntreprise::fiche($label), 201);
    }

    /**
     * PUT /api/entreprise/labels/{label} --- nom, numero, date_fin.
     *
     * @param Request $request
     * @param int $label
     * @return JsonResponse
     */
    public function update(Request $request, int $label): JsonResponse
    {
        abort_unless($request->user()->can('parametres.gerer'), 403);
        $fiche = Label::query()->findOrFail($label);
        $fiche->fill($this->valider($request, false));
        $modifies = array_keys($fiche->getDirty());
        $fiche->save();

        if ($modifies !== []) {
            $this->journaliser($request, $fiche, 'label_modifie', 'modifié', $modifies);
        }

        return response()->json(LabelsEntreprise::fiche($fiche));
    }

    /**
     * GET /api/entreprise/labels/{label}/visuel
     *
     * @param int $label
     * @return Response
     */
    public function visuel(int $label): Response
    {
        $visuel = LabelsEntreprise::lireVisuel(Label::query()->findOrFail($label));
        abort_if($visuel === null, 404);

        return response($visuel['contenu'], 200, [
            'Content-Type' => $visuel['mime'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * POST /api/entreprise/labels/{label}/visuel --- champ « visuel » (fichier).
     *
     * @param Request $request
     * @param int $label
     * @return JsonResponse
     */
    public function envoyerVisuel(Request $request, int $label): JsonResponse
    {
        abort_unless($request->user()->can('parametres.gerer'), 403);
        $fiche = Label::query()->findOrFail($label);
        $request->validate(['visuel' => ImageEnvoyee::regles()], ImageEnvoyee::messages('visuel'));

        LabelsEntreprise::enregistrerVisuel($fiche, $request->file('visuel'));
        $this->journaliser($request, $fiche, 'label_modifie', 'modifié', ['visuel']);

        return response()->json(LabelsEntreprise::fiche($fiche));
    }

    /**
     * DELETE /api/entreprise/labels/{label} --- archive le label et retire son visuel.
     *
     * @param Request $request
     * @param int $label
     * @return Response
     */
    public function destroy(Request $request, int $label): Response
    {
        abort_unless($request->user()->can('parametres.gerer'), 403);
        $fiche = Label::query()->findOrFail($label);
        LabelsEntreprise::supprimerVisuel($fiche);
        $fiche->delete();
        $this->journaliser($request, $fiche, 'label_archive', 'archivé');

        return response()->noContent();
    }

    /**
     * @param Request $request
     * @param bool $creation
     * @return array<string, mixed> Les champs du label (sans le fichier).
     */
    private function valider(Request $request, bool $creation): array
    {
        $donnees = $request->validate([
            'nom' => [$creation ? 'required' : 'sometimes', 'string', 'max:100'],
            'numero' => ['sometimes', 'nullable', 'string', 'max:100'],
            'date_fin' => ['sometimes', 'nullable', 'date'],
            'visuel' => $creation ? ImageEnvoyee::regles(false) : ['prohibited'],
        ], ImageEnvoyee::messages('visuel'));
        unset($donnees['visuel']);

        return $donnees;
    }

    /**
     * @param Request $request
     * @param Label $label
     * @param string $evenement
     * @param string $verbe
     * @param list<string> $champs
     * @return void
     */
    private function journaliser(Request $request, Label $label, string $evenement, string $verbe, array $champs = []): void
    {
        activity()
            ->performedOn($label)
            ->causedBy($request->user())
            ->event($evenement)
            ->withProperties(array_filter([
                'nom' => $label->nom,
                'numero' => $label->numero,
                'champs' => $champs ?: null,
            ], fn ($valeur): bool => $valeur !== null))
            ->log(sprintf('Label %s %s.', $label->nom, $verbe));
    }
}
