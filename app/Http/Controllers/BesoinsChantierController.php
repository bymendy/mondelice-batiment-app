<?php

namespace App\Http\Controllers;

use App\Models\Chantier;
use App\Models\CommandeFournisseur;
use App\Models\CommandeFournisseurLigne;
use App\Models\Fournisseur;
use App\Services\Achats\BesoinsChantier;
use App\Services\Achats\FicheCommande;
use App\Services\Achats\NumerotationCommandes;
use App\Services\Achats\StatutsCommande;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Besoins en fournitures d'un chantier, et commandes préparées à partir de
 * ces besoins (tâche 3.10, lot A3, règles du 16 décembre 2026).
 *
 * L'application propose, l'utilisateur valide : elle ne crée que des
 * brouillons, un par fournisseur, jamais une commande passée. Elle ne modifie
 * jamais une commande existante. Aucun droit nouveau : voir les besoins
 * demande commandes_fournisseur.voir, créer les commandes demande
 * commandes_fournisseur.creer.
 */
class BesoinsChantierController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [
            new Middleware('can:chantiers.voir'),
            new Middleware('can:commandes_fournisseur.voir', only: ['index']),
            new Middleware('can:commandes_fournisseur.creer', only: ['commander']),
        ];
    }

    /**
     * GET /api/chantiers/{chantier}/besoins-fournitures --- ce que le devis
     * accepté et ses avenants demandent, ce qui est déjà commandé, ce qui reste.
     *
     * @param int $chantier
     * @return JsonResponse
     */
    public function index(int $chantier): JsonResponse
    {
        return response()->json(BesoinsChantier::pour(Chantier::query()->findOrFail($chantier)));
    }

    /**
     * POST /api/chantiers/{chantier}/commandes-depuis-besoins --- crée un
     * brouillon de commande par fournisseur, avec les besoins choisis.
     *
     * Corps : `lignes`, et pour chacune `cle` (celle du besoin), `quantite`
     * (par défaut le reste à commander), `fournisseur_id` (par défaut celui de
     * la Base ; obligatoire s'il est inconnu), `prix_unitaire_ht` (par défaut
     * le prix d'achat actuel de la Base), `taux_tva` (20 par défaut).
     *
     * @param Request $request
     * @param NumerotationCommandes $numerotation
     * @param int $chantier
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function commander(Request $request, NumerotationCommandes $numerotation, int $chantier): JsonResponse
    {
        $fiche = Chantier::query()->findOrFail($chantier);
        $donnees = $request->validate([
            'lignes' => ['required', 'array', 'min:1', 'max:500'],
            'lignes.*.cle' => ['required', 'string', 'max:40'],
            'lignes.*.quantite' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:99999999'],
            'lignes.*.fournisseur_id' => ['sometimes', 'nullable', 'integer'],
            'lignes.*.prix_unitaire_ht' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'lignes.*.taux_tva' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
        ]);
        if (in_array((string) $fiche->statut, ['annule', 'clos'], true)) {
            throw ValidationException::withMessages(['chantier' => 'On ne commande pas pour un chantier annulé ou clos.']);
        }

        $calcul = BesoinsChantier::pour($fiche);
        $besoins = collect($calcul['besoins'])->keyBy('cle');
        $fournisseurs = [];
        $parFournisseur = [];
        $erreurs = [];
        $vues = [];
        foreach (array_values($donnees['lignes']) as $rang => $entree) {
            $besoin = $besoins->get((string) $entree['cle']);
            if ($besoin === null) {
                $erreurs["lignes.{$rang}.cle"] = 'Ce besoin n\'existe pas pour ce chantier.';

                continue;
            }
            if (isset($vues[$besoin['cle']])) {
                $erreurs["lignes.{$rang}.cle"] = 'Ce besoin est cité deux fois.';

                continue;
            }
            $vues[$besoin['cle']] = true;
            if (! $besoin['commandable']) {
                $erreurs["lignes.{$rang}.cle"] = 'Cette fourniture est archivée dans la Base : commandez-la à la main.';

                continue;
            }

            $quantite = ($entree['quantite'] ?? null) !== null ? round((float) $entree['quantite'], 4) : (float) $besoin['reste_a_commander'];
            if ($quantite <= 0) {
                $erreurs["lignes.{$rang}.quantite"] = 'Tout est déjà commandé pour cette fourniture : donnez une quantité pour en commander davantage.';
            }

            $fournisseurId = ($entree['fournisseur_id'] ?? null) ?? ($besoin['fournisseur']['id'] ?? null);
            if ($fournisseurId === null) {
                $erreurs["lignes.{$rang}.fournisseur_id"] = 'Le fournisseur de cette fourniture n\'est pas connu : choisissez-le.';
            } else {
                $fournisseurs[$fournisseurId] ??= Fournisseur::query()->find($fournisseurId);
                if ($fournisseurs[$fournisseurId] === null || ! $fournisseurs[$fournisseurId]->actif) {
                    $erreurs["lignes.{$rang}.fournisseur_id"] = 'Ce fournisseur n\'existe pas, ou il est archivé ou inactif : choisissez-en un autre.';
                }
            }

            $prix = ($entree['prix_unitaire_ht'] ?? null) ?? $besoin['prix_achat_ht'];
            if ($prix === null) {
                $erreurs["lignes.{$rang}.prix_unitaire_ht"] = 'Cette fourniture n\'a pas de prix d\'achat connu : saisissez le prix.';
            }

            if ($fournisseurId !== null && ! isset($erreurs["lignes.{$rang}.fournisseur_id"])) {
                $parFournisseur[$fournisseurId][] = [
                    'fourniture_id' => $besoin['fourniture_id'],
                    'designation' => $besoin['designation'],
                    'reference' => $besoin['reference'],
                    'unite' => $besoin['unite'],
                    'quantite' => $quantite,
                    'prix_unitaire_ht' => $prix,
                    'taux_tva' => $entree['taux_tva'] ?? 20,
                ];
            }
        }
        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }

        $auteur = $request->user();
        $commandes = DB::transaction(function () use ($parFournisseur, $fiche, $numerotation, $auteur, $calcul): array {
            $creees = [];
            foreach ($parFournisseur as $fournisseurId => $lignes) {
                $commande = new CommandeFournisseur(['fournisseur_id' => $fournisseurId, 'chantier_id' => $fiche->getKey()]);
                $commande->forceFill(['statut' => StatutsCommande::INITIAL, 'cree_par' => $auteur->getKey()]);
                $commande->save();
                $numerotation->attribuer($commande);

                foreach ($lignes as $rang => $valeurs) {
                    $ligne = new CommandeFournisseurLigne($valeurs);
                    $ligne->forceFill(['commande_fournisseur_id' => $commande->getKey(), 'ordre' => $rang + 1]);
                    $ligne->calculerTotal()->save();
                }
                $commande->recalculerTotaux();

                activity()
                    ->performedOn($commande)
                    ->causedBy($auteur)
                    ->event('created')
                    ->withProperties([
                        'fournisseur_id' => $commande->fournisseur_id,
                        'chantier_id' => $commande->chantier_id,
                        'origine' => 'besoins_chantier',
                        'devis' => array_column($calcul['devis'], 'numero'),
                        'lignes' => count($lignes),
                    ])
                    ->log(sprintf('Commande %s créée depuis les besoins du chantier %s.', $commande->numero, $fiche->numero));

                $creees[] = $commande;
            }

            return $creees;
        });

        return response()->json([
            'commandes' => array_map(fn (CommandeFournisseur $c): array => FicheCommande::pour($c->refresh(), $auteur), $commandes),
            'besoins' => BesoinsChantier::pour($fiche)['besoins'],
        ], 201);
    }
}
