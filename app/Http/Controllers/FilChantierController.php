<?php

namespace App\Http\Controllers;

use App\Models\Chantier;
use App\Services\Chantiers\FilChantier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Le fil du chantier (tâche 3.15, lots D et E) : le journal du chantier, de ses
 * situations, de ses factures, de ses commandes, de son stock, de son planning
 * et de son outillage, et ses heures pointées jour par jour, dans une seule
 * liste ordonnée.
 *
 * Voir le fil demande chantiers.voir. Chaque famille suit ensuite son
 * propre droit de voir : voir App\Services\Chantiers\FilChantier.
 */
class FilChantierController extends Controller
{
    /**
     * GET /api/chantiers/{chantier}/fil --- une page du fil, du plus récent
     * au plus ancien. Filtres : `famille` (une famille, plusieurs séparées
     * par une virgule, ou un tableau), `par_page` (25 par défaut, 100 au plus).
     *
     * @param Request $request
     * @param int $chantier
     * @return JsonResponse
     */
    public function index(Request $request, int $chantier): JsonResponse
    {
        abort_unless($request->user()->can('chantiers.voir'), 403);
        $trouve = Chantier::query()->findOrFail($chantier);

        $saisie = $request->input('famille');
        $request->merge(['famille' => $saisie === null || $saisie === '' ? [] : (is_array($saisie) ? array_values($saisie) : array_map('trim', explode(',', (string) $saisie)))]);
        $donnees = $request->validate([
            'famille' => ['array'],
            'famille.*' => [Rule::in(array_keys(FilChantier::FAMILLES))],
            'par_page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $visibles = FilChantier::famillesVisibles($request->user(), $trouve);
        $page = FilChantier::page($trouve, $request->user(), $donnees['famille'] ?? [], (int) ($donnees['par_page'] ?? FilChantier::PAR_PAGE));

        return response()->json(array_merge($page->toArray(), [
            'chantier' => ['id' => $trouve->getKey(), 'numero' => $trouve->numero, 'titre' => $trouve->titre],
            // Les familles que ce lecteur voit : l'interface ne propose que ces filtres.
            'familles' => array_map(fn (string $cle, string $libelle): array => ['famille' => $cle, 'libelle' => $libelle], array_keys($visibles), array_values($visibles)),
        ]));
    }
}
