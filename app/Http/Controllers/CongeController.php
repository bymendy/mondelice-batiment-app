<?php

namespace App\Http\Controllers;

use App\Models\Conge;
use App\Models\User;
use App\Services\Planning\FicheConge;
use App\Services\Planning\GestionConges;
use App\Services\Planning\GestionPlanning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Les demandes de congés (tâche 3.11, lot PL2, règles du 18 décembre 2026).
 *
 *  - Poser un congé ne demande aucune permission : tout utilisateur
 *    connecté le peut.
 *  - Décider demande `conges.valider` (Direction, Ressources Humaines).
 *  - Chacun voit ses propres demandes ; un valideur les voit toutes. La
 *    demande d'un autre répond 404 pour qui n'est pas valideur.
 *  - Les absences (`GET /api/absences`) ne disent que « absent » : la
 *    personne et la période, jamais le type ni le commentaire.
 *  - Les règles sont dans GestionConges.
 */
class CongeController extends Controller
{
    private const RELATIONS = ['utilisateur', 'saisiPar:id,name', 'decidePar:id,name'];

    private const PERIODE_MAX_JOURS = 62;

    /**
     * GET /api/conges --- ses demandes ; toutes, pour un valideur.
     *
     * Query params : statut, utilisateur_id (valideur), a_traiter (1 : ce
     * qui attend une décision du lecteur), les_miennes (1), par_page.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $lecteur = $request->user();
        $valideur = GestionConges::estValideur($lecteur);
        $requete = Conge::query()->with(self::RELATIONS);

        if (! $valideur || $request->boolean('les_miennes')) {
            $requete->where('utilisateur_id', $lecteur->getKey());
        } elseif ($request->filled('utilisateur_id')) {
            $requete->where('utilisateur_id', $request->integer('utilisateur_id'));
        }
        if ($request->filled('statut')) {
            $requete->where('statut', (string) $request->input('statut'));
        }
        if ($valideur && $request->boolean('a_traiter')) {
            // En attente, ou validé avec une annulation demandée ; jamais les siennes.
            $requete->where('utilisateur_id', '!=', $lecteur->getKey())
                ->where(fn ($q) => $q->where('statut', Conge::EN_ATTENTE)
                    ->orWhere(fn ($v) => $v->where('statut', Conge::VALIDEE)->whereNotNull('annulation_demandee_le')));
        }

        $parPage = min(max($request->integer('par_page', 25), 1), 100);
        $page = $requete->orderByDesc('premier_jour')->orderByDesc('id')->paginate($parPage);
        $page->getCollection()->transform(fn (Conge $conge): array => FicheConge::pour($conge, $lecteur));
        if ($valideur && $request->boolean('a_traiter')) {
            // Un valideur des Ressources Humaines ne décide pas des congés de la Direction ni des RH.
            $page->setCollection($page->getCollection()->filter(
                fn (array $fiche): bool => array_intersect(['valider', 'repondre_annulation'], $fiche['actions_possibles']) !== []
            )->values());
        }

        return response()->json($page);
    }

    /**
     * GET /api/absences --- qui est absent sur une période (congés validés).
     *
     * Query params : du, au (obligatoires, 62 jours au plus), utilisateur_id.
     * Ceux qui voient tout le planning ou décident des congés voient les
     * absences de tous ; les autres, les leurs.
     *
     * @param Request $request
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function absences(Request $request): JsonResponse
    {
        $donnees = $request->validate([
            'du' => ['required', 'date'],
            'au' => ['required', 'date'],
            'utilisateur_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        $du = Carbon::parse((string) $donnees['du'], GestionPlanning::FUSEAU)->startOfDay();
        $au = Carbon::parse((string) $donnees['au'], GestionPlanning::FUSEAU)->startOfDay();
        if ($au->lessThan($du)) {
            throw ValidationException::withMessages(['au' => 'La fin de la période vient après son début.']);
        }
        $jours = (int) round(Carbon::parse($du->toDateString(), 'UTC')->diffInDays(Carbon::parse($au->toDateString(), 'UTC')));
        if ($jours >= self::PERIODE_MAX_JOURS) {
            throw ValidationException::withMessages(['au' => sprintf('La période demandée couvre %d jours au plus.', self::PERIODE_MAX_JOURS)]);
        }
        $fuseau = (string) config('app.timezone');
        $personne = ($donnees['utilisateur_id'] ?? null) === null ? null : (int) $donnees['utilisateur_id'];

        return response()->json([
            'du' => $du->toDateString(),
            'au' => $au->toDateString(),
            'absences' => FicheConge::absences($request->user(), $du->copy()->setTimezone($fuseau), $au->copy()->addDay()->setTimezone($fuseau), $personne),
        ]);
    }

    /**
     * POST /api/conges --- pose une demande.
     *
     * Corps : `type`, `premier_jour`, `dernier_jour`, `debut_apres_midi`,
     * `fin_matin`, `commentaire`, et, pour un valideur qui saisit pour
     * quelqu'un d'autre, `utilisateur_id`.
     *
     * @param Request $request
     * @param GestionConges $conges
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function store(Request $request, GestionConges $conges): JsonResponse
    {
        $auteur = $request->user();
        $donnees = $request->validate([
            'type' => ['required', Rule::in(array_keys(Conge::TYPES))],
            'premier_jour' => ['required', 'date'],
            'dernier_jour' => ['required', 'date'],
            'debut_apres_midi' => ['sometimes', 'boolean'],
            'fin_matin' => ['sometimes', 'boolean'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'utilisateur_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $personne = $auteur;
        if (($donnees['utilisateur_id'] ?? null) !== null && (int) $donnees['utilisateur_id'] !== (int) $auteur->getKey()) {
            // Seul un valideur saisit une demande pour quelqu'un d'autre.
            abort_unless(GestionConges::estValideur($auteur), 403, 'Seul un valideur saisit un congé pour quelqu\'un d\'autre.');
            $personne = User::query()->where('tenant_id', $auteur->tenant_id)->find($donnees['utilisateur_id']);
            if ($personne === null) {
                throw ValidationException::withMessages(['utilisateur_id' => 'Cette personne ne fait pas partie de l\'entreprise.']);
            }
        }
        $donnees['debut_apres_midi'] = $request->boolean('debut_apres_midi');
        $donnees['fin_matin'] = $request->boolean('fin_matin');

        $conge = $conges->demander($personne, $donnees, $auteur);

        return response()->json(FicheConge::pour($conge->refresh()->load(self::RELATIONS), $auteur), 201);
    }

    /**
     * GET /api/conges/{conge}
     *
     * @param Request $request
     * @param int $conge
     * @return JsonResponse
     */
    public function show(Request $request, int $conge): JsonResponse
    {
        return response()->json(FicheConge::pour($this->trouver($request, $conge), $request->user()));
    }

    /**
     * POST /api/conges/{conge}/valider --- `confirmation` si la personne a
     * des interventions pendant son congé (sans elle : 409).
     *
     * @param Request $request
     * @param GestionConges $conges
     * @param int $conge
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function valider(Request $request, GestionConges $conges, int $conge): JsonResponse
    {
        $this->exigerValideur($request);
        $fiche = $this->trouver($request, $conge);
        $request->validate(['confirmation' => ['sometimes', 'boolean']]);
        $conges->valider($fiche, $request->boolean('confirmation'), $request->user());

        return $this->rendre($request, $fiche);
    }

    /**
     * POST /api/conges/{conge}/refuser --- `motif` obligatoire.
     *
     * @param Request $request
     * @param GestionConges $conges
     * @param int $conge
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function refuser(Request $request, GestionConges $conges, int $conge): JsonResponse
    {
        $this->exigerValideur($request);
        $fiche = $this->trouver($request, $conge);
        $donnees = $request->validate(['motif' => ['sometimes', 'nullable', 'string', 'max:1000']]);
        $conges->refuser($fiche, $donnees['motif'] ?? null, $request->user());

        return $this->rendre($request, $fiche);
    }

    /**
     * POST /api/conges/{conge}/annuler --- annule une demande en attente ;
     * pour un congé validé, demande l'annulation (le demandeur) ou l'annule
     * avec un motif (un valideur).
     *
     * @param Request $request
     * @param GestionConges $conges
     * @param int $conge
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function annuler(Request $request, GestionConges $conges, int $conge): JsonResponse
    {
        $fiche = $this->trouver($request, $conge);
        $donnees = $request->validate(['motif' => ['sometimes', 'nullable', 'string', 'max:1000']]);
        $conges->annuler($fiche, $donnees['motif'] ?? null, $request->user());

        return $this->rendre($request, $fiche);
    }

    /**
     * POST /api/conges/{conge}/annulation --- un valideur répond à une
     * demande d'annulation : `accepter` (oui ou non), `motif` pour refuser.
     *
     * @param Request $request
     * @param GestionConges $conges
     * @param int $conge
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function annulation(Request $request, GestionConges $conges, int $conge): JsonResponse
    {
        $this->exigerValideur($request);
        $fiche = $this->trouver($request, $conge);
        $donnees = $request->validate([
            'accepter' => ['required', 'boolean'],
            'motif' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        $conges->repondreAnnulation($fiche, $request->boolean('accepter'), $donnees['motif'] ?? null, $request->user());

        return $this->rendre($request, $fiche);
    }

    /**
     * La demande, dans le périmètre du lecteur : la sienne, celle qu'il a
     * saisie, ou toutes pour un valideur.
     *
     * @param Request $request
     * @param int $id
     * @return Conge
     */
    private function trouver(Request $request, int $id): Conge
    {
        $lecteur = $request->user();

        return Conge::query()
            ->with(self::RELATIONS)
            ->when(! GestionConges::estValideur($lecteur), fn ($q) => $q->where('utilisateur_id', $lecteur->getKey()))
            ->findOrFail($id);
    }

    /**
     * @param Request $request
     * @param Conge $conge
     * @return JsonResponse
     */
    private function rendre(Request $request, Conge $conge): JsonResponse
    {
        return response()->json(FicheConge::pour($conge->refresh()->load(self::RELATIONS), $request->user()));
    }

    /**
     * @param Request $request
     * @return void
     */
    private function exigerValideur(Request $request): void
    {
        abort_unless(GestionConges::estValideur($request->user()), 403, 'Décider d\'un congé est réservé à la Direction et aux Ressources Humaines.');
    }
}
