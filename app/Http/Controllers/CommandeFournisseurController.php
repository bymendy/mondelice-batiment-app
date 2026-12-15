<?php

namespace App\Http\Controllers;

use App\Models\Chantier;
use App\Models\CommandeFournisseur;
use App\Models\Fournisseur;
use App\Services\Achats\FicheCommande;
use App\Services\Achats\NumerotationCommandes;
use App\Services\Achats\StatutsCommande;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Commandes fournisseur : liste, fiche, création, modification, suppression
 * (tâche 3.10, lot A1, règles du 15 décembre 2026).
 *
 *  - Droits : commandes_fournisseur.voir, .creer, .modifier, .supprimer
 *    (Direction et Conducteur de travaux ; l'Administratif voit). Une
 *    commande est visible de toute l'entreprise.
 *  - Le fournisseur est obligatoire, actif et non archivé. Le chantier est
 *    facultatif ; il ne doit être ni annulé ni clos.
 *  - Seul un brouillon se modifie et se supprime (suppression douce) ; son
 *    numéro n'est pas réutilisé.
 *  - Les totaux se calculent à partir des lignes (CommandeFournisseurLigneController).
 *
 * Les passages de statut et la réception viennent au lot A2.
 */
class CommandeFournisseurController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [
            new Middleware('can:commandes_fournisseur.voir', only: ['index', 'show']),
            new Middleware('can:commandes_fournisseur.creer', only: ['store']),
            new Middleware('can:commandes_fournisseur.modifier', only: ['update']),
            new Middleware('can:commandes_fournisseur.supprimer', only: ['destroy']),
        ];
    }

    /**
     * Liste paginée.
     *
     * Query params : fournisseur_id, chantier_id, statut, recherche (numéro,
     * référence chez le fournisseur, nom du fournisseur), par_page (défaut 25,
     * max 100).
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $requete = CommandeFournisseur::query()->with(['fournisseur:id,nom,reference,deleted_at', 'chantier:id,numero,titre,statut,deleted_at']);

        foreach (['fournisseur_id', 'chantier_id'] as $champ) {
            if ($request->filled($champ)) {
                $requete->where($champ, $request->integer($champ));
            }
        }

        if ($request->filled('statut')) {
            $requete->where('statut', (string) $request->input('statut'));
        }

        if ($request->filled('recherche')) {
            $terme = (string) $request->string('recherche');
            $requete->where(function (Builder $q) use ($terme): void {
                $q->where('numero', 'ilike', "%{$terme}%")
                    ->orWhere('reference_fournisseur', 'ilike', "%{$terme}%")
                    ->orWhereHas('fournisseur', fn (Builder $f) => $f->where('nom', 'ilike', "%{$terme}%"));
            });
        }

        $parPage = min(max($request->integer('par_page', 25), 1), 100);
        $page = $requete->orderByDesc('id')->paginate($parPage);
        $page->getCollection()->transform(fn (CommandeFournisseur $commande): array => array_merge($commande->toArray(), [
            'statut_libelle' => StatutsCommande::libelle((string) $commande->statut),
        ]));

        return response()->json($page);
    }

    /**
     * Crée une commande numérotée, au statut « Brouillon », sans ligne.
     *
     * @param Request $request
     * @param NumerotationCommandes $numerotation
     * @return JsonResponse
     *
     * @throws ValidationException Si les données ne respectent pas les règles.
     */
    public function store(Request $request, NumerotationCommandes $numerotation): JsonResponse
    {
        $donnees = $this->valider($request, null);
        $auteur = $request->user();

        $commande = DB::transaction(function () use ($donnees, $numerotation, $auteur): CommandeFournisseur {
            $commande = new CommandeFournisseur($donnees);
            $commande->forceFill(['statut' => StatutsCommande::INITIAL, 'cree_par' => $auteur->getKey()]);
            $commande->save();
            $numerotation->attribuer($commande);

            return $commande;
        });

        activity()
            ->performedOn($commande)
            ->causedBy($auteur)
            ->event('created')
            ->withProperties(['fournisseur_id' => $commande->fournisseur_id, 'chantier_id' => $commande->chantier_id])
            ->log(sprintf('Commande %s créée.', $commande->numero));

        return response()->json(FicheCommande::pour($commande->refresh()), 201);
    }

    /**
     * @param int $commande
     * @return JsonResponse
     */
    public function show(int $commande): JsonResponse
    {
        return response()->json(FicheCommande::pour(CommandeFournisseur::query()->findOrFail($commande)));
    }

    /**
     * Modifie l'en-tête d'une commande encore « Brouillon ».
     *
     * @param Request $request
     * @param int $commande
     * @return JsonResponse
     *
     * @throws ValidationException Si la commande n'est plus un brouillon, ou si les données ne respectent pas les règles.
     */
    public function update(Request $request, int $commande): JsonResponse
    {
        $fiche = CommandeFournisseur::query()->findOrFail($commande);
        self::exigerBrouillon($fiche);
        $fiche->fill($this->valider($request, $fiche));

        $changements = [];
        foreach ($fiche->getDirty() as $champ => $valeur) {
            $changements[$champ] = ['avant' => $fiche->getRawOriginal($champ), 'apres' => $fiche->getAttributes()[$champ] ?? null];
        }
        // Les notes sont internes : le journal dit qu'elles ont changé, sans les recopier.
        if (isset($changements['notes'])) {
            $changements['notes'] = ['modifiees' => true];
        }
        $fiche->save();

        if ($changements !== []) {
            activity()
                ->performedOn($fiche)
                ->causedBy($request->user())
                ->event('updated')
                ->withProperties(['changements' => $changements])
                ->log(sprintf('Commande %s modifiée.', $fiche->numero));
        }

        return response()->json(FicheCommande::pour($fiche->refresh()));
    }

    /**
     * Supprime une commande encore « Brouillon » (suppression douce). Son
     * numéro reste pris.
     *
     * @param Request $request
     * @param int $commande
     * @return JsonResponse
     *
     * @throws ValidationException Si la commande n'est plus un brouillon.
     */
    public function destroy(Request $request, int $commande): JsonResponse
    {
        $fiche = CommandeFournisseur::query()->findOrFail($commande);
        self::exigerBrouillon($fiche);

        $fiche->delete();

        activity()
            ->performedOn($fiche)
            ->causedBy($request->user())
            ->event('deleted')
            ->log(sprintf('Commande %s supprimée.', $fiche->numero));

        return response()->json(null, 204);
    }

    /**
     * Refuse (422) toute modification d'une commande qui n'est plus un brouillon.
     *
     * @param CommandeFournisseur $commande
     * @return void
     *
     * @throws ValidationException
     */
    public static function exigerBrouillon(CommandeFournisseur $commande): void
    {
        if ((string) $commande->statut !== StatutsCommande::INITIAL) {
            throw ValidationException::withMessages([
                'commande' => sprintf(
                    'Seule une commande « Brouillon » se modifie ou se supprime. Cette commande est « %s ».',
                    StatutsCommande::libelle((string) $commande->statut)
                ),
            ]);
        }
    }

    /**
     * Contrôle les données d'une création (`$commande` vide) ou d'une
     * modification, et rend les champs à enregistrer.
     *
     * @param Request $request
     * @param CommandeFournisseur|null $commande
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function valider(Request $request, ?CommandeFournisseur $commande): array
    {
        $creation = $commande === null;
        $donnees = $request->validate([
            'fournisseur_id' => [$creation ? 'required' : 'sometimes', 'integer'],
            'chantier_id' => ['sometimes', 'nullable', 'integer'],
            'commandee_le' => ['sometimes', 'nullable', 'date'],
            'livraison_prevue_le' => ['sometimes', 'nullable', 'date'],
            'lieu_livraison' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reference_fournisseur' => ['sometimes', 'nullable', 'string', 'max:80'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);
        $erreurs = [];

        // Le fournisseur : de l'entreprise (le modèle ne voit qu'elle), actif et non archivé.
        if (array_key_exists('fournisseur_id', $donnees) && ($creation || (int) $donnees['fournisseur_id'] !== (int) $commande->fournisseur_id)) {
            $fournisseur = Fournisseur::query()->find($donnees['fournisseur_id']);
            if ($fournisseur === null) {
                $erreurs['fournisseur_id'] = 'Ce fournisseur n\'existe pas, ou il est archivé.';
            } elseif (! $fournisseur->actif) {
                $erreurs['fournisseur_id'] = 'Ce fournisseur n\'est plus actif.';
            }
        }

        // Le chantier : facultatif ; ni annulé, ni clos.
        if (($donnees['chantier_id'] ?? null) !== null && ($creation || (int) $donnees['chantier_id'] !== (int) $commande->chantier_id)) {
            $chantier = Chantier::query()->find($donnees['chantier_id']);
            if ($chantier === null) {
                $erreurs['chantier_id'] = 'Ce chantier n\'existe pas.';
            } elseif (in_array((string) $chantier->statut, ['annule', 'clos'], true)) {
                $erreurs['chantier_id'] = 'On ne commande pas pour un chantier annulé ou clos.';
            }
        }

        // Les dates : la livraison prévue ne précède pas la commande.
        $du = array_key_exists('commandee_le', $donnees) ? $donnees['commandee_le'] : $commande?->commandee_le?->toDateString();
        $au = array_key_exists('livraison_prevue_le', $donnees) ? $donnees['livraison_prevue_le'] : $commande?->livraison_prevue_le?->toDateString();
        if ($du !== null && $au !== null && strtotime((string) $au) < strtotime((string) $du)) {
            $erreurs['livraison_prevue_le'] = 'La livraison prévue ne peut pas précéder la date de commande.';
        }

        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }

        return $donnees;
    }
}
