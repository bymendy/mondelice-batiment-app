<?php

namespace App\Http\Controllers;

use App\Models\Adresse;
use App\Models\Client;
use App\Models\Devis;
use App\Services\Devis\AccesDevis;
use App\Services\Devis\DuplicationDevis;
use App\Services\Devis\StatutsDevis;
use App\Services\Devis\VersionsDevis;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;

/**
 * « Dupliquer » un devis (lot V2). Permission : devis.creer (Direction,
 * Commercial), comme pour créer un devis.
 */
class DuplicationDevisController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [new Middleware('can:devis.creer')];
    }

    /**
     * Champs facultatifs : `client_id` (un autre client ; par défaut le même),
     * `adresse_chantier_id` (une adresse de chantier du client de la copie),
     * `titre`, `portee` (`prive` par défaut), `confirmation`.
     *
     * Pour un autre client, les notes du devis copié ne sont pas reprises ;
     * la réponse le dit (`notes_recopiees`). Un nouveau `titre` est alors
     * obligatoire, et la réponse porte un `avertissement` de relecture.
     *
     * Si un devis ouvert a le même client, le même chantier et le même
     * montant, la réponse est un 409 qui liste ces devis ; renvoyer la
     * demande avec `confirmation: true` crée la copie.
     *
     * @param Request $request
     * @param int $devis Devis à copier.
     * @param DuplicationDevis $service
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function store(Request $request, int $devis, DuplicationDevis $service): JsonResponse
    {
        $source = AccesDevis::visibles($request->user())->findOrFail($devis);

        $donnees = $request->validate([
            'client_id' => ['sometimes', 'integer'],
            'adresse_chantier_id' => ['sometimes', 'nullable', 'integer'],
            'titre' => ['sometimes', 'nullable', 'string', 'max:200'],
            'portee' => ['sometimes', 'in:prive,entreprise'],
            'confirmation' => ['sometimes', 'boolean'],
        ]);

        if ($source->devis_parent_id !== null) {
            throw ValidationException::withMessages([
                'devis' => 'Un avenant ne se duplique pas : il n\'a de sens qu\'avec son devis d\'origine.',
            ]);
        }

        $clientId = (int) ($donnees['client_id'] ?? $source->client_id);
        $autreClient = $clientId !== (int) $source->client_id;
        if ($autreClient && ! Client::query()->whereKey($clientId)->exists()) {
            throw ValidationException::withMessages(['client_id' => 'Ce client n\'existe pas.']);
        }

        // L'adresse de chantier appartient au client : avec un autre client, elle ne suit pas.
        $adresseId = array_key_exists('adresse_chantier_id', $donnees)
            ? $donnees['adresse_chantier_id']
            : ($autreClient ? null : $source->adresse_chantier_id);
        if (array_key_exists('adresse_chantier_id', $donnees) && $adresseId !== null
            && ! Adresse::query()->whereKey($adresseId)->where('client_id', $clientId)->where('type', 'chantier')->exists()) {
            throw ValidationException::withMessages([
                'adresse_chantier_id' => 'Cette adresse de chantier n\'appartient pas à ce client.',
            ]);
        }
        $adresseId = $adresseId === null ? null : (int) $adresseId;

        // Autre client : le titre ne suit pas d'office. Il est imprimé sur le devis et peut nommer le premier client.
        if ($autreClient && trim((string) ($donnees['titre'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'titre' => 'Donnez un titre à la copie : pour un autre client, le titre du devis d\'origine n\'est pas repris.',
            ]);
        }

        if (! $request->boolean('confirmation')) {
            $doublons = $service->doublons($source, $request->user(), $clientId, $adresseId);
            if ($doublons->isNotEmpty()) {
                return response()->json([
                    'message' => 'Un devis ouvert a déjà le même client, le même chantier et le même montant. Confirmez pour créer la copie.',
                    'confirmation_requise' => true,
                    'doublons' => $doublons->map(fn (Devis $doublon): array => [
                        'id' => $doublon->getKey(),
                        'numero' => $doublon->numero,
                        'titre' => $doublon->titre,
                        'statut' => (string) $doublon->statut,
                        'statut_libelle' => StatutsDevis::libelle((string) $doublon->statut),
                        'total_ht' => (float) $doublon->total_ht,
                    ])->values()->all(),
                ], 409);
            }
        }

        $copie = $service->dupliquer($source, $request->user(), [
            'client_id' => $clientId,
            'adresse_chantier_id' => $adresseId,
            'titre' => $donnees['titre'] ?? null,
            'portee' => $donnees['portee'] ?? null,
        ]);

        return response()->json(array_merge($copie->toArray(), [
            'statut_libelle' => StatutsDevis::libelle((string) $copie->statut),
            'macro_etat' => StatutsDevis::macroEtat((string) $copie->statut),
            'duplique_de' => ['id' => $source->getKey(), 'numero' => $source->numero],
            // Faux quand la copie est faite pour un autre client : les notes n'ont pas suivi.
            'notes_recopiees' => ! $autreClient,
            // Le contenu copié peut lui aussi nommer le premier client : l'écran affiche ce rappel.
            'avertissement' => $autreClient
                ? 'Copie faite pour un autre client : relisez les libellés, les emplacements et les descriptifs avant d\'envoyer.'
                : null,
        ], VersionsDevis::pour($copie, $request->user())), 201);
    }
}
