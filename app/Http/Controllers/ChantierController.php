<?php

namespace App\Http\Controllers;

use App\Models\Adresse;
use App\Models\Chantier;
use App\Models\Client;
use App\Models\Opportunite;
use App\Models\User;
use App\Services\Chantiers\FicheChantier;
use App\Services\Chantiers\NumerotationChantiers;
use App\Services\Chantiers\StatutsChantier;
use App\Services\Devis\AccesDevis;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Chantiers : fiche, liste, création, modification, suppression (tâche 3.8,
 * lot C1, règles du 11 décembre 2026).
 *
 *  - Droits : chantiers.voir, chantiers.creer, chantiers.modifier,
 *    chantiers.supprimer. Un chantier est visible de toute l'entreprise : il
 *    n'y a pas de chantier privé, même si son devis l'était.
 *  - Création avec ou sans devis. Avec un devis : il doit être un devis
 *    d'origine, accepté, visible de l'auteur, et sans chantier ; le client,
 *    l'adresse et l'affaire viennent du devis.
 *  - Le client, l'adresse et le devis ne changent plus dès que le chantier
 *    n'est plus « Créé ».
 *  - Seul un chantier « Créé » se supprime (suppression douce) ; son numéro
 *    n'est pas réutilisé.
 *  - Le montant du marché se lit sur le devis et ses avenants ; il n'est
 *    montré qu'aux rôles qui ont devis.voir.
 *
 * Les passages de statut sont dans ChantierStatutController (lot C2).
 */
class ChantierController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [
            new Middleware('can:chantiers.voir', only: ['index', 'show']),
            new Middleware('can:chantiers.creer', only: ['store']),
            new Middleware('can:chantiers.modifier', only: ['update']),
            new Middleware('can:chantiers.supprimer', only: ['destroy']),
        ];
    }

    /**
     * Liste paginée.
     *
     * Query params : client_id, responsable_id, opportunite_id, statut,
     * recherche (numéro, titre, nom du client), par_page (défaut 25, max 100).
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $requete = Chantier::query()->with(['client', 'adresseChantier', 'responsable:id,name']);

        foreach (['client_id', 'responsable_id', 'opportunite_id'] as $champ) {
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
                    ->orWhere('titre', 'ilike', "%{$terme}%")
                    ->orWhereHas('client', fn (Builder $c) => $c
                        ->where('nom', 'ilike', "%{$terme}%")
                        ->orWhere('prenom', 'ilike', "%{$terme}%")
                        ->orWhere('raison_sociale', 'ilike', "%{$terme}%"));
            });
        }

        $parPage = min(max($request->integer('par_page', 25), 1), 100);
        $page = $requete->orderByDesc('id')->paginate($parPage);
        $page->getCollection()->transform(fn (Chantier $chantier): array => array_merge($chantier->toArray(), [
            'statut_libelle' => StatutsChantier::libelle((string) $chantier->statut),
        ]));

        return response()->json($page);
    }

    /**
     * Crée un chantier numéroté, au statut « Créé ».
     *
     * @param Request $request
     * @param NumerotationChantiers $numerotation
     * @return JsonResponse
     *
     * @throws ValidationException Si les données ne respectent pas les règles.
     */
    public function store(Request $request, NumerotationChantiers $numerotation): JsonResponse
    {
        $donnees = $this->valider($request, null);
        $auteur = $request->user();

        $chantier = DB::transaction(function () use ($donnees, $numerotation, $auteur): Chantier {
            $chantier = new Chantier($donnees);
            $chantier->forceFill(['statut' => StatutsChantier::INITIAL, 'cree_par' => $auteur->getKey()]);
            $chantier->save();
            $numerotation->attribuer($chantier);

            return $chantier;
        });

        activity()
            ->performedOn($chantier)
            ->causedBy($auteur)
            ->event('created')
            ->withProperties(['devis_id' => $chantier->devis_id, 'client_id' => $chantier->client_id])
            ->log(sprintf('Chantier %s créé.', $chantier->numero));

        return response()->json($this->fiche($chantier->refresh(), $auteur), 201);
    }

    /**
     * @param Request $request
     * @param int $chantier
     * @return JsonResponse
     */
    public function show(Request $request, int $chantier): JsonResponse
    {
        return response()->json($this->fiche(Chantier::query()->findOrFail($chantier), $request->user()));
    }

    /**
     * Modifie un chantier. Le client, l'adresse et le devis ne changent que
     * tant que le chantier est « Créé ».
     *
     * @param Request $request
     * @param int $chantier
     * @return JsonResponse
     *
     * @throws ValidationException Si les données ne respectent pas les règles.
     */
    public function update(Request $request, int $chantier): JsonResponse
    {
        $fiche = Chantier::query()->findOrFail($chantier);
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
                ->log(sprintf('Chantier %s modifié.', $fiche->numero));
        }

        return response()->json($this->fiche($fiche->refresh(), $request->user()));
    }

    /**
     * Supprime un chantier encore « Créé » (suppression douce). Ensuite, un
     * chantier s'annule : il ne se supprime plus.
     *
     * @param Request $request
     * @param int $chantier
     * @return JsonResponse
     *
     * @throws ValidationException Si le chantier n'est plus « Créé ».
     */
    public function destroy(Request $request, int $chantier): JsonResponse
    {
        $fiche = Chantier::query()->findOrFail($chantier);
        if ((string) $fiche->statut !== StatutsChantier::INITIAL) {
            throw ValidationException::withMessages([
                'chantier' => 'Seul un chantier encore « Créé » se supprime. Ce chantier a commencé son parcours : annulez-le.',
            ]);
        }
        // Tâche 3.11, lot PL1 : un chantier qui a des interventions ne s'efface pas.
        if (\App\Models\Intervention::query()->where('chantier_id', $fiche->getKey())->exists()) {
            throw ValidationException::withMessages([
                'chantier' => 'Ce chantier a des interventions au planning : il ne se supprime pas. Annulez-le.',
            ]);
        }
        // Tâche 3.14 : un chantier qui a une facture, même en brouillon, ne s'efface pas.
        if (\App\Models\Facture::query()->where('chantier_id', $fiche->getKey())->exists()) {
            throw ValidationException::withMessages([
                'chantier' => 'Ce chantier a des factures : il ne se supprime pas. Annulez-le.',
            ]);
        }

        $fiche->delete();

        activity()
            ->performedOn($fiche)
            ->causedBy($request->user())
            ->event('deleted')
            ->log(sprintf('Chantier %s supprimé.', $fiche->numero));

        return response()->json(null, 204);
    }

    /**
     * Contrôle les données d'une création (`$chantier` vide) ou d'une
     * modification, et rend les champs à enregistrer.
     *
     * @param Request $request
     * @param Chantier|null $chantier
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function valider(Request $request, ?Chantier $chantier): array
    {
        $creation = $chantier === null;
        $donnees = $request->validate([
            'titre' => [$creation && ! $request->filled('devis_id') ? 'required' : 'sometimes', 'string', 'max:200'],
            'client_id' => ['sometimes', 'integer'],
            'adresse_chantier_id' => ['sometimes', 'integer'],
            'opportunite_id' => ['sometimes', 'nullable', 'integer'],
            'devis_id' => ['sometimes', 'nullable', 'integer'],
            'responsable_id' => ['sometimes', 'nullable', 'integer'],
            'debut_prevu_le' => ['sometimes', 'nullable', 'date'],
            'fin_prevue_le' => ['sometimes', 'nullable', 'date'],
            'debut_reel_le' => ['sometimes', 'nullable', 'date'],
            'fin_reelle_le' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);
        $erreurs = [];

        // Le client, l'adresse et le devis sont figés dès que le chantier n'est plus « Créé ».
        if (! $creation && (string) $chantier->statut !== StatutsChantier::INITIAL) {
            foreach (['client_id', 'adresse_chantier_id', 'devis_id'] as $champ) {
                // Tâche 3.9 : une adresse encore vide (devis accepté sans adresse) peut toujours être complétée.
                if ($champ === 'adresse_chantier_id' && $chantier->adresse_chantier_id === null) {
                    continue;
                }
                if (array_key_exists($champ, $donnees) && (int) $donnees[$champ] !== (int) $chantier->{$champ}) {
                    $erreurs[$champ] = 'Ce champ ne change plus : le chantier n\'est plus « Créé ».';
                }
            }
            if ($erreurs !== []) {
                throw ValidationException::withMessages($erreurs);
            }
        }

        // Le devis, s'il change : il apporte le client, l'adresse et l'affaire.
        $devisId = array_key_exists('devis_id', $donnees) ? $donnees['devis_id'] : $chantier?->devis_id;
        if (array_key_exists('devis_id', $donnees) && $devisId !== null && (int) $devisId !== (int) $chantier?->devis_id) {
            $devis = AccesDevis::visibles($request->user())->find($devisId);
            $refus = match (true) {
                $devis === null => 'Ce devis n\'existe pas.',
                $devis->devis_parent_id !== null => 'Un chantier se rattache au devis d\'origine, pas à un avenant.',
                (string) $devis->statut !== 'accepte' => 'Seul un devis accepté peut donner un chantier.',
                Chantier::query()->where('devis_id', $devis->getKey())->when(! $creation, fn (Builder $q) => $q->whereKeyNot($chantier->getKey()))->exists() => 'Ce devis a déjà un chantier.',
                array_key_exists('client_id', $donnees) && (int) $donnees['client_id'] !== (int) $devis->client_id => 'Ce devis appartient à un autre client.',
                default => null,
            };
            if ($refus !== null) {
                throw ValidationException::withMessages(['devis_id' => $refus]);
            }

            $donnees['client_id'] = $devis->client_id;
            $donnees['adresse_chantier_id'] = $donnees['adresse_chantier_id'] ?? $devis->adresse_chantier_id;
            $donnees['opportunite_id'] = array_key_exists('opportunite_id', $donnees) ? $donnees['opportunite_id'] : $devis->opportunite_id;
            $donnees['titre'] = $donnees['titre'] ?? ($creation ? (trim((string) $devis->titre) !== '' ? $devis->titre : 'Chantier du devis ' . $devis->numero) : $chantier->titre);
        }

        // Le client : obligatoire, et de l'entreprise (le modèle ne voit qu'elle).
        $clientId = $donnees['client_id'] ?? $chantier?->client_id;
        if ($clientId === null) {
            $erreurs['client_id'] = 'Le client est obligatoire.';
        } elseif (array_key_exists('client_id', $donnees) && ! Client::query()->whereKey($clientId)->exists()) {
            $erreurs['client_id'] = 'Ce client n\'existe pas.';
        } elseif (! $creation && $devisId !== null && array_key_exists('client_id', $donnees) && (int) $clientId !== (int) $chantier->client_id
            && ! array_key_exists('devis_id', $donnees)) {
            $erreurs['client_id'] = 'Le client est celui du devis du chantier.';
        }

        // L'adresse : obligatoire, et c'est une adresse de chantier de ce client.
        $adresseId = array_key_exists('adresse_chantier_id', $donnees) ? $donnees['adresse_chantier_id'] : $chantier?->adresse_chantier_id;
        $clientChange = ! $creation && (int) $clientId !== (int) $chantier->client_id;
        if ($adresseId === null) {
            // Tâche 3.9 : un chantier né d'un devis sans adresse reste modifiable ; l'adresse se complète ensuite.
            if ($creation || array_key_exists('adresse_chantier_id', $donnees)) {
                $erreurs['adresse_chantier_id'] = 'L\'adresse du chantier est obligatoire.';
            }
        } elseif (! isset($erreurs['client_id']) && ($creation || $clientChange || array_key_exists('adresse_chantier_id', $donnees))
            && ! Adresse::query()->whereKey($adresseId)->where('client_id', $clientId)->where('type', 'chantier')->exists()) {
            $erreurs['adresse_chantier_id'] = 'Cette adresse de chantier n\'appartient pas à ce client.';
        }

        // L'affaire : facultative, et c'est une affaire de ce client.
        if (! isset($erreurs['client_id']) && ($donnees['opportunite_id'] ?? null) !== null
            && ! Opportunite::query()->whereKey($donnees['opportunite_id'])->where('client_id', $clientId)->exists()) {
            $erreurs['opportunite_id'] = 'Cette affaire n\'existe pas pour ce client.';
        }

        // Le responsable : un utilisateur de l'entreprise qui peut modifier les chantiers.
        if (($donnees['responsable_id'] ?? null) !== null) {
            $responsable = User::query()->find($donnees['responsable_id']);
            if ($responsable === null || (string) $responsable->tenant_id !== (string) tenant_id() || ! $responsable->can('chantiers.modifier')) {
                $erreurs['responsable_id'] = 'Le responsable doit être un utilisateur de l\'entreprise qui peut modifier les chantiers.';
            }
        }

        // Les dates : la fin ne précède pas le début.
        foreach ([['debut_prevu_le', 'fin_prevue_le'], ['debut_reel_le', 'fin_reelle_le']] as [$debut, $fin]) {
            $du = array_key_exists($debut, $donnees) ? $donnees[$debut] : $chantier?->{$debut}?->toDateString();
            $au = array_key_exists($fin, $donnees) ? $donnees[$fin] : $chantier?->{$fin}?->toDateString();
            if ($du !== null && $au !== null && strtotime((string) $au) < strtotime((string) $du)) {
                $erreurs[$fin] = 'La date de fin ne peut pas précéder la date de début.';
            }
        }

        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }

        return $donnees;
    }

    /**
     * Chantier avec ses liens, son libellé de statut et le montant du marché.
     *
     * @param Chantier $chantier
     * @param User $utilisateur
     * @return array<string, mixed>
     */
    private function fiche(Chantier $chantier, User $utilisateur): array
    {
        // Lot C2 : la fiche est construite par FicheChantier (passages possibles et historique compris).
        return FicheChantier::pour($chantier, $utilisateur);
    }
}
