<?php

namespace App\Http\Controllers;

use App\Models\CommandeFournisseurLigne;
use App\Models\Fournisseur;
use App\Models\Outil;
use App\Models\OutilEvenement;
use App\Services\Devis\AutomatisationsDevis;
use App\Services\Outillage\DroitsOutillage;
use App\Services\Outillage\FicheOutil;
use App\Services\Outillage\GestionOutils;
use App\Services\Outillage\NumerotationOutils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * L'outillage (tâche 3.10, lot A5, règles du 16 décembre 2026).
 *
 *  - Droits : ils ne sont pas dans la matrice des permissions. La Direction
 *    choisit, dans les réglages, les rôles qui voient et ceux qui gèrent
 *    (DroitsOutillage). Elle-même voit et gère toujours. Le Salarié terrain
 *    n'a pas accès.
 *  - Un outil se crée « en service », « au dépôt », avec un numéro interne.
 *  - L'état et la place ne se changent pas par la modification : ils
 *    changent par un événement (GestionOutils).
 *  - Seul un outil sans historique se supprime ; sinon, on le met au rebut.
 *  - Le prix d'achat suit `bibliotheque.voir_prix_achat`.
 */
class OutilController extends Controller
{
    /**
     * GET /api/outils --- liste paginée, et totaux de l'inventaire.
     *
     * Query params : etat, place, chantier_id, detenteur_id, recherche
     * (désignation, numéro, numéro de série, marque, modèle, catégorie),
     * inventaire (1 = sans les outils perdus ou au rebut), controle_depasse
     * (1), par_page (défaut 25, max 100).
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $this->exigerVoir($request);
        $utilisateur = $request->user();
        $aujourdhui = AutomatisationsDevis::aujourdhui()->toDateString();
        $requete = Outil::query()->with(['chantier', 'detenteur:id,name']);

        foreach (['etat', 'place'] as $champ) {
            if ($request->filled($champ)) {
                $requete->where($champ, (string) $request->input($champ));
            }
        }
        foreach (['chantier_id', 'detenteur_id'] as $champ) {
            if ($request->filled($champ)) {
                $requete->where($champ, $request->integer($champ));
            }
        }
        if ($request->boolean('inventaire')) {
            $requete->whereNotIn('etat', Outil::HORS_INVENTAIRE);
        }
        if ($request->boolean('controle_depasse')) {
            $requete->whereNotIn('etat', Outil::HORS_INVENTAIRE)->whereNotNull('prochain_controle_le')->where('prochain_controle_le', '<', $aujourdhui);
        }
        if ($request->filled('recherche')) {
            $terme = (string) $request->string('recherche');
            $requete->where(function (Builder $q) use ($terme): void {
                foreach (['designation', 'numero', 'numero_serie', 'marque', 'modele', 'categorie'] as $rang => $champ) {
                    $q->{$rang === 0 ? 'where' : 'orWhere'}($champ, 'ilike', "%{$terme}%");
                }
            });
        }

        $parPage = min(max($request->integer('par_page', 25), 1), 100);
        $page = $requete->orderByDesc('id')->paginate($parPage);
        $page->getCollection()->transform(fn (Outil $outil): array => FicheOutil::resume($outil, $utilisateur));

        // Les totaux portent sur tout l'inventaire de l'entreprise, sans tenir compte des filtres ni de la page.
        $inventaire = fn (): Builder => Outil::query()->whereNotIn('etat', Outil::HORS_INVENTAIRE);

        return response()->json(array_merge($page->toArray(), [
            'totaux' => [
                'outils_a_l_inventaire' => $inventaire()->count(),
                'valeur_achat_ht' => $utilisateur->can('bibliotheque.voir_prix_achat')
                    ? number_format((float) $inventaire()->sum('prix_achat_ht'), 2, '.', '')
                    : null,
                'controles_depasses' => $inventaire()->whereNotNull('prochain_controle_le')->where('prochain_controle_le', '<', $aujourdhui)->count(),
            ],
        ]));
    }

    /**
     * GET /api/outils/proposition?commande_fournisseur_ligne_id=… --- la fiche
     * pré-remplie d'un outil, depuis une ligne de commande reçue. Rien n'est
     * créé : l'utilisateur complète (numéro de série) et envoie la création.
     *
     * @param Request $request
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function proposition(Request $request): JsonResponse
    {
        $this->exigerGerer($request);
        $donnees = $request->validate(['commande_fournisseur_ligne_id' => ['required', 'integer']]);
        $ligne = $this->ligneRecue($donnees['commande_fournisseur_ligne_id']);
        $prix = $request->user()->can('bibliotheque.voir_prix_achat');

        return response()->json([
            'commande_fournisseur_ligne_id' => $ligne->getKey(),
            'commande' => ['id' => $ligne->commande->getKey(), 'numero' => $ligne->commande->numero],
            'quantite_recue' => number_format((float) $ligne->quantite_recue, 4, '.', ''),
            // Pour 2 perceuses reçues, on crée deux fiches : ce compteur dit où l'on en est.
            'outils_deja_crees' => Outil::query()->where('commande_fournisseur_ligne_id', $ligne->getKey())->count(),
            'outil' => array_merge($this->depuisLigne($ligne), $prix ? [] : ['prix_achat_ht' => null]),
        ]);
    }

    /**
     * POST /api/outils --- crée un outil, « en service », « au dépôt », avec
     * son numéro. Avec `commande_fournisseur_ligne_id`, les champs absents
     * sont repris de la ligne de commande.
     *
     * @param Request $request
     * @param NumerotationOutils $numerotation
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function store(Request $request, NumerotationOutils $numerotation): JsonResponse
    {
        $this->exigerGerer($request);
        $ligne = null;
        if ($request->filled('commande_fournisseur_ligne_id')) {
            $ligne = $this->ligneRecue($request->validate(['commande_fournisseur_ligne_id' => ['integer']])['commande_fournisseur_ligne_id']);
            $request->merge(array_merge($this->depuisLigne($ligne), $request->except('commande_fournisseur_ligne_id')));
        }
        $donnees = $this->valider($request, null);
        $auteur = $request->user();

        $outil = DB::transaction(function () use ($donnees, $ligne, $numerotation, $auteur): Outil {
            $outil = new Outil($donnees);
            $outil->forceFill([
                'etat' => Outil::EN_SERVICE,
                'place' => Outil::DEPOT,
                'commande_fournisseur_ligne_id' => $ligne?->getKey(),
                'cree_par' => $auteur->getKey(),
            ]);
            $outil->save();
            $numerotation->attribuer($outil);

            activity()
                ->performedOn($outil)
                ->causedBy($auteur)
                ->event('created')
                ->withProperties(['numero' => $outil->numero, 'designation' => $outil->designation, 'numero_serie' => $outil->numero_serie, 'commande' => $ligne?->commande?->numero])
                ->log(sprintf('Outil %s créé : %s.', $outil->numero, $outil->designation));

            return $outil;
        });

        return response()->json(FicheOutil::pour($outil->refresh(), $auteur), 201);
    }

    /**
     * GET /api/outils/{outil} --- la fiche et son historique.
     *
     * @param Request $request
     * @param int $outil
     * @return JsonResponse
     */
    public function show(Request $request, int $outil): JsonResponse
    {
        $this->exigerVoir($request);

        return response()->json(FicheOutil::pour(Outil::query()->findOrFail($outil), $request->user()));
    }

    /**
     * PUT /api/outils/{outil} --- modifie la fiche. L'état et la place ne se
     * changent pas ici.
     *
     * @param Request $request
     * @param int $outil
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function update(Request $request, int $outil): JsonResponse
    {
        $this->exigerGerer($request);
        $fiche = Outil::query()->findOrFail($outil);
        $donnees = $this->valider($request, $fiche);
        $auteur = $request->user();

        DB::transaction(function () use ($fiche, $donnees, $auteur): void {
            $fiche->fill($donnees);
            $changes = $fiche->getDirty();
            if ($changes === []) {
                return;
            }
            $avant = array_intersect_key($fiche->getOriginal(), $changes);
            $fiche->save();
            // Les notes ne sont pas recopiées au journal : il dit seulement qu'elles ont changé.
            $masquer = fn (array $valeurs): array => array_key_exists('notes', $valeurs) ? array_merge($valeurs, ['notes' => '(modifiées)']) : $valeurs;

            activity()
                ->performedOn($fiche)
                ->causedBy($auteur)
                ->event('updated')
                ->withProperties(['avant' => $masquer($avant), 'apres' => $masquer($changes)])
                ->log(sprintf('Outil %s modifié.', $fiche->numero));
        });

        return response()->json(FicheOutil::pour($fiche->refresh(), $auteur));
    }

    /**
     * DELETE /api/outils/{outil} --- supprime une fiche créée par erreur.
     * Refusé dès que l'outil a un historique : on le met au rebut.
     *
     * @param Request $request
     * @param int $outil
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function destroy(Request $request, int $outil): JsonResponse
    {
        $this->exigerGerer($request);
        $fiche = Outil::query()->findOrFail($outil);
        if (OutilEvenement::query()->where('outil_id', $fiche->getKey())->exists()) {
            throw ValidationException::withMessages(['outil' => 'Cet outil a un historique : il ne se supprime plus. Mettez-le au rebut.']);
        }

        DB::transaction(function () use ($fiche, $request): void {
            $fiche->delete();
            activity()
                ->performedOn($fiche)
                ->causedBy($request->user())
                ->event('deleted')
                ->withProperties(['numero' => $fiche->numero, 'designation' => $fiche->designation])
                ->log(sprintf('Outil %s supprimé.', $fiche->numero));
        });

        return response()->json(null, 204);
    }

    /**
     * POST /api/outils/{outil}/evenements --- enregistre un mouvement, un
     * changement d'état ou un contrôle.
     *
     * Corps : `type`, `date` (aujourd'hui par défaut), `note`, et selon le type :
     *  - `sortie` : `chantier_id` ou `detenteur_id` ;
     *  - `reparation` : `reparateur` ;
     *  - `panne`, `retrouve` : `note` obligatoire ;
     *  - `perte`, `rebut` : `note` obligatoire et `confirmation` (sans elle : 409) ;
     *  - `controle` : `resultat`, et `prochain_controle_le` si on veut le fixer ;
     *  - `retour`, `remise_en_service` : rien de plus.
     *
     * @param Request $request
     * @param GestionOutils $gestion
     * @param int $outil
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function evenement(Request $request, GestionOutils $gestion, int $outil): JsonResponse
    {
        $this->exigerGerer($request);
        $fiche = Outil::query()->findOrFail($outil);
        $donnees = $request->validate([
            'type' => ['required', Rule::in(array_keys(OutilEvenement::TYPES))],
            'date' => ['sometimes', 'nullable', 'date'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'confirmation' => ['sometimes', 'boolean'],
            'chantier_id' => ['sometimes', 'nullable', 'integer'],
            'detenteur_id' => ['sometimes', 'nullable', 'integer'],
            'reparateur' => ['sometimes', 'nullable', 'string', 'max:160'],
            'resultat' => ['sometimes', 'nullable', 'string', 'max:20'],
            'prochain_controle_le' => ['sometimes', 'nullable', 'date'],
        ]);
        $donnees['confirmation'] = $request->boolean('confirmation');
        $gestion->enregistrer($fiche, $donnees['type'], $donnees, $request->user());

        return response()->json(FicheOutil::pour($fiche->refresh(), $request->user()), 201);
    }

    /**
     * @param Request $request
     * @param Outil|null $outil L'outil modifié, ou rien à la création.
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function valider(Request $request, ?Outil $outil): array
    {
        $parfois = $outil === null ? [] : ['sometimes'];
        $donnees = $request->validate([
            'designation' => array_merge($parfois, ['required', 'string', 'max:255']),
            'marque' => ['sometimes', 'nullable', 'string', 'max:120'],
            'modele' => ['sometimes', 'nullable', 'string', 'max:120'],
            'numero_serie' => ['sometimes', 'nullable', 'string', 'max:120'],
            'categorie' => ['sometimes', 'nullable', 'string', 'max:120'],
            'date_achat' => ['sometimes', 'nullable', 'date'],
            'prix_achat_ht' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'fournisseur_id' => ['sometimes', 'nullable', 'integer'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'controle_periodicite_mois' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:120'],
            'prochain_controle_le' => ['sometimes', 'nullable', 'date'],
        ]);

        $erreurs = [];
        if (! empty($donnees['date_achat']) && Carbon::parse((string) $donnees['date_achat'])->toDateString() > AutomatisationsDevis::aujourdhui()->toDateString()) {
            $erreurs['date_achat'] = 'La date d\'achat ne peut pas être dans le futur.';
        }
        if (($donnees['fournisseur_id'] ?? null) !== null && Fournisseur::query()->find($donnees['fournisseur_id']) === null) {
            $erreurs['fournisseur_id'] = 'Ce fournisseur n\'existe pas, ou il est archivé.';
        }
        if (array_key_exists('numero_serie', $donnees)) {
            $serie = trim((string) $donnees['numero_serie']);
            $donnees['numero_serie'] = $serie === '' ? null : $serie;
            if ($serie !== '' && Outil::query()
                ->whereRaw('lower(numero_serie) = ?', [mb_strtolower($serie)])
                ->when($outil !== null, fn (Builder $q) => $q->whereKeyNot($outil->getKey()))
                ->exists()) {
                $erreurs['numero_serie'] = 'Ce numéro de série est déjà celui d\'un autre outil.';
            }
        }
        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }

        return $donnees;
    }

    /**
     * La ligne de commande d'où l'on crée un outil : elle doit être reçue, au moins en partie.
     *
     * @param int|string $id
     * @return CommandeFournisseurLigne
     *
     * @throws ValidationException
     */
    private function ligneRecue(int|string $id): CommandeFournisseurLigne
    {
        $ligne = CommandeFournisseurLigne::query()->with('commande')->find($id);
        if ($ligne === null || $ligne->commande === null) {
            throw ValidationException::withMessages(['commande_fournisseur_ligne_id' => 'Cette ligne de commande n\'existe pas.']);
        }
        if ((float) $ligne->quantite_recue <= 0) {
            throw ValidationException::withMessages(['commande_fournisseur_ligne_id' => 'Cette ligne n\'a pas encore été reçue : on crée la fiche de l\'outil à sa réception.']);
        }

        return $ligne;
    }

    /**
     * Ce qu'une ligne de commande donne à la fiche d'un outil.
     *
     * @param CommandeFournisseurLigne $ligne
     * @return array<string, mixed>
     */
    private function depuisLigne(CommandeFournisseurLigne $ligne): array
    {
        return [
            'designation' => $ligne->designation,
            'fournisseur_id' => $ligne->commande->fournisseur_id,
            'date_achat' => $ligne->commande->commandee_le?->toDateString(),
            'prix_achat_ht' => number_format((float) $ligne->prix_unitaire_ht, 2, '.', ''),
        ];
    }

    /**
     * @param Request $request
     * @return void
     */
    private function exigerVoir(Request $request): void
    {
        abort_unless(DroitsOutillage::voit($request->user()), 403, 'Vous n\'avez pas accès à l\'outillage : la Direction règle cet accès.');
    }

    /**
     * @param Request $request
     * @return void
     */
    private function exigerGerer(Request $request): void
    {
        abort_unless(DroitsOutillage::gere($request->user()), 403, 'Vous ne pouvez pas gérer l\'outillage : la Direction règle ce droit.');
    }
}
