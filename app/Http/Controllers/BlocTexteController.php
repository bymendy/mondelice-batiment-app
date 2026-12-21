<?php

namespace App\Http\Controllers;

use App\Models\BlocTexte;
use App\Services\Entreprise\BlocsTexte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Blocs de texte de l'entreprise, imprimés sur ses devis (lot P3a, règles du
 * 8 décembre 2026) : « Nos engagements », mentions libres, gestion des déchets.
 *
 *  - Lecture : tout utilisateur connecté de l'entreprise.
 *  - Modification : `parametres.gerer` (Direction, Administratif).
 *  - 4 000 caractères de texte au plus ; un bloc vide n'est pas imprimé.
 *  - « Nos engagements » et les mentions libres acceptent la mise en forme et la
 *    couleur (TexteEnrichi, 21 décembre 2026) ; la gestion des déchets reste du texte simple.
 *  - Chaque modification est journalisée, avec l'ancien et le nouveau texte.
 */
class BlocTexteController extends Controller
{
    /**
     * GET /api/entreprise/blocs-texte
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->reponse($request));
    }

    /**
     * PUT /api/entreprise/blocs-texte --- seuls les blocs et les champs envoyés changent.
     * Exemple : {"engagements": {"contenu": "...", "position": "debut"}, "dechets": {"contenu": "..."}}
     *
     * @param Request $request
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function update(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('parametres.gerer'), 403);

        $regles = [];
        foreach (BlocTexte::TYPES as $type) {
            $regles[$type] = ['sometimes', 'array'];
            $regles[$type . '.contenu'] = ['sometimes', 'nullable', 'string'];
            $regles[$type . '.position'] = ['sometimes', Rule::in(BlocTexte::POSITIONS)];
        }
        $donnees = $request->validate($regles);

        $changements = [];
        foreach (BlocTexte::TYPES as $type) {
            if (! isset($donnees[$type])) {
                continue;
            }
            $bloc = BlocTexte::query()->firstOrNew(['type' => $type]);
            $avant = ['contenu' => (string) $bloc->contenu, 'position' => (string) $bloc->position];

            if (array_key_exists('contenu', $donnees[$type])) {
                // « Nos engagements » et les mentions libres acceptent la mise en forme ; la gestion des déchets reste du texte simple.
                $riche = in_array($type, BlocTexte::MISE_EN_FORME, true);
                $contenu = $riche ? \App\Support\TexteEnrichi::nettoyer($donnees[$type]['contenu']) : BlocsTexte::nettoyer($donnees[$type]['contenu']);
                if (($riche ? \App\Support\TexteEnrichi::longueur($contenu) : mb_strlen($contenu)) > BlocTexte::LONGUEUR_MAX || strlen($contenu) > \App\Support\TexteEnrichi::TAILLE_MAX) {
                    throw ValidationException::withMessages([
                        $type . '.contenu' => sprintf('Ce texte dépasse %d caractères.', BlocTexte::LONGUEUR_MAX),
                    ]);
                }
                $bloc->contenu = $contenu === '' ? null : $contenu;
            }
            if (array_key_exists('position', $donnees[$type])) {
                $bloc->position = $donnees[$type]['position'];
            }

            $apres = ['contenu' => (string) $bloc->contenu, 'position' => (string) $bloc->position];
            if ($apres !== $avant) {
                $bloc->save();
                $changements[$type] = ['avant' => $avant, 'apres' => $apres];
            }
        }

        if ($changements !== []) {
            activity()
                ->causedBy($request->user())
                ->event('blocs_texte')
                ->withProperties(['blocs' => $changements])
                ->log(sprintf('Blocs de texte modifiés : %s.', implode(', ', array_keys($changements))));
        }

        return response()->json($this->reponse($request));
    }

    /**
     * @param Request $request
     * @return array<string, mixed>
     */
    private function reponse(Request $request): array
    {
        return array_merge(BlocsTexte::tous(), [
            'longueur_max' => BlocTexte::LONGUEUR_MAX,
            // Blocs qui acceptent la mise en forme, et palette des couleurs.
            'mise_en_forme' => BlocTexte::MISE_EN_FORME,
            'couleurs' => \App\Support\TexteEnrichi::COULEURS,
            'modifiable' => $request->user()->can('parametres.gerer'),
        ]);
    }
}
