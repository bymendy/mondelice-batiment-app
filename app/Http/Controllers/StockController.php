<?php

namespace App\Http\Controllers;

use App\Models\Chantier;
use App\Models\Fourniture;
use App\Models\MouvementStock;
use App\Models\Stock;
use App\Services\Stock\FicheStock;
use App\Services\Stock\GestionStock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Le stock des fournitures (tâche 3.10, lot A4, règles du 16 décembre 2026).
 *
 *  - Droits : `stock.voir` (Direction, Conducteur de travaux, Administratif)
 *    pour lire ; `stock.gerer` (Direction, Conducteur de travaux) pour
 *    enregistrer un mouvement.
 *  - Les coûts et les valeurs ne sont montrés qu'à ceux qui ont
 *    `bibliotheque.voir_prix_achat`.
 *  - Un mouvement ne se modifie pas et ne s'efface pas : il n'y a ni PUT ni
 *    DELETE. Les règles sont dans GestionStock.
 */
class StockController extends Controller implements HasMiddleware
{
    private const RELATIONS = ['chantier:id,numero,titre,deleted_at', 'auteur:id,name', 'ligneRecue.reception.commande'];

    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [
            new Middleware('can:stock.voir', only: ['index', 'show', 'mouvements']),
            new Middleware('can:stock.gerer', only: ['store']),
        ];
    }

    /**
     * GET /api/stock --- les articles en stock, et la valeur totale du stock.
     *
     * Query params : recherche (désignation, référence), fournisseur_id,
     * en_stock (1 = seulement les quantités supérieures à zéro), par_page
     * (défaut 25, max 100). Ne sont listées que les fournitures qui ont eu
     * au moins un mouvement.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $prix = $this->voitLesPrix($request);
        $requete = Stock::query()->with('fourniture.fournisseur');

        if ($request->boolean('en_stock')) {
            $requete->where('quantite', '>', 0);
        }
        if ($request->filled('fournisseur_id') || $request->filled('recherche')) {
            $fournisseur = $request->filled('fournisseur_id') ? $request->integer('fournisseur_id') : null;
            $terme = $request->filled('recherche') ? (string) $request->string('recherche') : null;
            $requete->whereHas('fourniture', function (Builder $q) use ($fournisseur, $terme): void {
                if ($fournisseur !== null) {
                    $q->where('fournisseur_id', $fournisseur);
                }
                if ($terme !== null) {
                    $q->where(fn (Builder $f) => $f->where('designation', 'ilike', "%{$terme}%")->orWhere('reference', 'ilike', "%{$terme}%"));
                }
            });
        }

        $parPage = min(max($request->integer('par_page', 25), 1), 100);
        $page = $requete->orderByDesc('id')->paginate($parPage);
        $page->getCollection()->transform(fn (Stock $stock): array => FicheStock::article($stock->fourniture, $stock, $prix));

        // La valeur de tout le stock de l'entreprise, sans tenir compte des filtres ni de la page.
        $valeur = (float) Stock::query()->selectRaw('COALESCE(SUM(ROUND(quantite * cout_moyen_ht, 2)), 0) AS valeur')->value('valeur');

        return response()->json(array_merge($page->toArray(), [
            'totaux' => [
                'articles_en_stock' => Stock::query()->where('quantite', '>', 0)->count(),
                'valeur_ht' => $prix ? number_format($valeur, 2, '.', '') : null,
            ],
        ]));
    }

    /**
     * GET /api/stock/{fourniture} --- un article, et ses cent derniers
     * mouvements, du plus récent au plus ancien.
     *
     * @param Request $request
     * @param int $fourniture
     * @return JsonResponse
     */
    public function show(Request $request, int $fourniture): JsonResponse
    {
        $fiche = Fourniture::withTrashed()->with('fournisseur')->findOrFail($fourniture);

        return response()->json($this->fiche($request, $fiche));
    }

    /**
     * GET /api/stock/mouvements --- les mouvements, du plus récent au plus ancien.
     *
     * Query params : fourniture_id, chantier_id, type, par_page (défaut 25, max 100).
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function mouvements(Request $request): JsonResponse
    {
        $prix = $this->voitLesPrix($request);
        $requete = MouvementStock::query()->with(array_merge(self::RELATIONS, ['fourniture:id,designation,reference,unite,deleted_at']));

        foreach (['fourniture_id', 'chantier_id'] as $champ) {
            if ($request->filled($champ)) {
                $requete->where($champ, $request->integer($champ));
            }
        }
        if ($request->filled('type')) {
            $requete->where('type', (string) $request->input('type'));
        }

        $parPage = min(max($request->integer('par_page', 25), 1), 100);
        $page = $requete->orderByDesc('id')->paginate($parPage);
        $page->getCollection()->transform(fn (MouvementStock $m): array => array_merge(FicheStock::mouvement($m, $prix), [
            'designation' => $m->fourniture?->designation,
            'unite' => $m->fourniture?->unite,
        ]));

        return response()->json($page);
    }

    /**
     * POST /api/stock/mouvements --- enregistre un mouvement.
     *
     * Corps : `type` (`entree`, `sortie`, `retour`, `correction`),
     * `fourniture_id`, `date` (aujourd'hui par défaut), `motif`, et selon le type :
     *  - entrée : `quantite`, `cout_unitaire_ht` ;
     *  - sortie, retour : `quantite`, `chantier_id` ;
     *  - correction : `quantite_comptee`, `motif` obligatoire, et
     *    `cout_unitaire_ht` si le stock était à zéro.
     *
     * @param Request $request
     * @param GestionStock $stock
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function store(Request $request, GestionStock $stock): JsonResponse
    {
        $types = [MouvementStock::ENTREE, MouvementStock::SORTIE, MouvementStock::RETOUR, MouvementStock::CORRECTION];
        $donnees = $request->validate([
            'type' => ['required', Rule::in($types)],
            'fourniture_id' => ['required', 'integer'],
            'quantite' => ['exclude_if:type,correction', 'required', 'numeric', 'gt:0', 'max:99999999'],
            'quantite_comptee' => ['exclude_unless:type,correction', 'required', 'numeric', 'min:0', 'max:99999999'],
            'cout_unitaire_ht' => ['required_if:type,entree', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'chantier_id' => ['required_if:type,sortie,retour', 'nullable', 'integer'],
            'date' => ['sometimes', 'nullable', 'date'],
            'motif' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $fourniture = Fourniture::withTrashed()->with('fournisseur')->find($donnees['fourniture_id']);
        if ($fourniture === null) {
            throw ValidationException::withMessages(['fourniture_id' => 'Cette fourniture n\'existe pas dans la Base.']);
        }
        $chantier = null;
        if (in_array($donnees['type'], [MouvementStock::SORTIE, MouvementStock::RETOUR], true)) {
            $chantier = Chantier::query()->find($donnees['chantier_id']);
            if ($chantier === null) {
                throw ValidationException::withMessages(['chantier_id' => 'Ce chantier n\'existe pas.']);
            }
        }

        $date = $donnees['date'] ?? null;
        $motif = $donnees['motif'] ?? null;
        $cout = isset($donnees['cout_unitaire_ht']) ? (float) $donnees['cout_unitaire_ht'] : null;
        $auteur = $request->user();

        $mouvement = match ($donnees['type']) {
            MouvementStock::ENTREE => $stock->entrer($fourniture, (float) $donnees['quantite'], (float) $cout, $date, $motif, $auteur),
            MouvementStock::SORTIE => $stock->sortir($fourniture, $chantier, (float) $donnees['quantite'], $date, $motif, $auteur),
            MouvementStock::RETOUR => $stock->retourner($fourniture, $chantier, (float) $donnees['quantite'], $date, $motif, $auteur),
            MouvementStock::CORRECTION => $stock->corriger($fourniture, (float) $donnees['quantite_comptee'], $motif, $cout, $date, $auteur),
        };

        return response()->json(array_merge($this->fiche($request, $fourniture), [
            'mouvement' => FicheStock::mouvement($mouvement->load(self::RELATIONS), $this->voitLesPrix($request)),
        ]), 201);
    }

    /**
     * @param Request $request
     * @param Fourniture $fourniture
     * @return array<string, mixed> L'article et ses cent derniers mouvements.
     */
    private function fiche(Request $request, Fourniture $fourniture): array
    {
        $prix = $this->voitLesPrix($request);
        $stock = Stock::query()->where('fourniture_id', $fourniture->getKey())->first();
        $mouvements = MouvementStock::query()->where('fourniture_id', $fourniture->getKey())->with(self::RELATIONS)->orderByDesc('id')->limit(100)->get();

        return array_merge(FicheStock::article($fourniture, $stock, $prix), [
            'mouvements' => $mouvements->map(fn (MouvementStock $m): array => FicheStock::mouvement($m, $prix))->all(),
        ]);
    }

    /**
     * @param Request $request
     * @return bool L'utilisateur voit-il les prix d'achat ?
     */
    private function voitLesPrix(Request $request): bool
    {
        return (bool) $request->user()?->can('bibliotheque.voir_prix_achat');
    }
}
