<?php

namespace App\Http\Controllers;

use App\Models\CommandeFournisseur;
use App\Models\CommandeFournisseurLigne;
use App\Models\Fourniture;
use App\Services\Achats\FicheCommande;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lignes d'une commande fournisseur (tâche 3.10, lot A1, règles du
 * 15 décembre 2026).
 *
 *  - Droit : commandes_fournisseur.modifier. Seul un brouillon change.
 *  - Une ligne vient de la Base de fournitures (`fourniture_id`) : elle copie
 *    la désignation, la référence, l'unité et le prix d'achat, puis reste
 *    figée. Ou elle se saisit à la main (ligne libre).
 *  - Le prix est un prix net, modifiable ; la TVA est à 20 % par défaut.
 *  - Chaque changement recalcule les totaux de la commande et s'écrit au journal.
 *
 * Chaque route répond par la fiche complète de la commande.
 */
class CommandeFournisseurLigneController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [new Middleware('can:commandes_fournisseur.modifier')];
    }

    /**
     * POST /api/commandes-fournisseur/{commande}/lignes --- ajoute une ligne.
     *
     * Corps : `fourniture_id` (ligne de la Base) ou `designation` et `unite`
     * (ligne libre) ; `quantite` (obligatoire) ; `prix_unitaire_ht` (repris de
     * la Base s'il est absent) ; `reference`, `taux_tva`, `ordre`.
     *
     * @param Request $request
     * @param int $commande
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function store(Request $request, int $commande): JsonResponse
    {
        $fiche = CommandeFournisseur::query()->findOrFail($commande);
        CommandeFournisseurController::exigerBrouillon($fiche);

        $donnees = $request->validate(array_merge($this->regles(), [
            'fourniture_id' => ['sometimes', 'nullable', 'integer'],
            'quantite' => ['required', 'numeric', 'gt:0', 'max:99999999'],
        ]));

        // Ligne de la Base : la ligne copie la fourniture ; ce qui est saisi l'emporte.
        $fourniture = null;
        if (($donnees['fourniture_id'] ?? null) !== null) {
            $fourniture = Fourniture::query()->find($donnees['fourniture_id']);
            if ($fourniture === null) {
                throw ValidationException::withMessages(['fourniture_id' => 'Cette fourniture n\'existe pas, ou elle est archivée.']);
            }
        }

        $valeurs = [
            'fourniture_id' => $fourniture?->getKey(),
            'designation' => $donnees['designation'] ?? $fourniture?->designation,
            'reference' => array_key_exists('reference', $donnees) ? $donnees['reference'] : $fourniture?->reference,
            'unite' => $donnees['unite'] ?? $fourniture?->unite,
            'quantite' => $donnees['quantite'],
            'prix_unitaire_ht' => $donnees['prix_unitaire_ht'] ?? $fourniture?->prix_achat_ht,
            'taux_tva' => $donnees['taux_tva'] ?? 20,
        ];
        $erreurs = [];
        foreach (['designation' => 'La désignation est obligatoire.', 'unite' => 'L\'unité est obligatoire.'] as $champ => $message) {
            if ($valeurs[$champ] === null || trim((string) $valeurs[$champ]) === '') {
                $erreurs[$champ] = $message;
            }
        }
        if ($valeurs['prix_unitaire_ht'] === null) {
            $erreurs['prix_unitaire_ht'] = $fourniture === null
                ? 'Le prix unitaire est obligatoire.'
                : 'Cette fourniture n\'a pas de prix d\'achat dans la Base : saisissez le prix.';
        }
        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }

        $ligne = DB::transaction(function () use ($fiche, $valeurs, $donnees): CommandeFournisseurLigne {
            $ligne = new CommandeFournisseurLigne($valeurs);
            $ligne->forceFill([
                'commande_fournisseur_id' => $fiche->getKey(),
                'ordre' => $donnees['ordre'] ?? ((int) CommandeFournisseurLigne::query()->where('commande_fournisseur_id', $fiche->getKey())->max('ordre')) + 1,
            ]);
            $ligne->calculerTotal()->save();
            $fiche->recalculerTotaux();

            return $ligne;
        });

        $this->journal($fiche, $request, 'ligne_ajoutee', 'ligne ajoutée', [
            'ligne_id' => $ligne->getKey(),
            'designation' => $ligne->designation,
            'fourniture_id' => $ligne->fourniture_id,
            'quantite' => (string) $ligne->quantite,
            'prix_unitaire_ht' => (string) $ligne->prix_unitaire_ht,
        ]);

        return response()->json(FicheCommande::pour($fiche->refresh()), 201);
    }

    /**
     * PUT /api/commandes-fournisseur/{commande}/lignes/{ligne} --- modifie une
     * ligne. La fourniture d'origine ne change pas : pour en changer, on
     * retire la ligne et on en ajoute une autre.
     *
     * @param Request $request
     * @param int $commande
     * @param int $ligne
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function update(Request $request, int $commande, int $ligne): JsonResponse
    {
        $fiche = CommandeFournisseur::query()->findOrFail($commande);
        $element = $fiche->lignes()->findOrFail($ligne);
        CommandeFournisseurController::exigerBrouillon($fiche);

        $donnees = $request->validate(array_merge($this->regles(), [
            'quantite' => ['sometimes', 'numeric', 'gt:0', 'max:99999999'],
        ]));
        foreach (['designation', 'unite', 'prix_unitaire_ht', 'taux_tva'] as $champ) {
            if (array_key_exists($champ, $donnees) && ($donnees[$champ] === null || trim((string) $donnees[$champ]) === '')) {
                throw ValidationException::withMessages([$champ => 'Ce champ ne peut pas être vide.']);
            }
        }

        $element->fill($donnees);
        $changements = [];
        foreach ($element->getDirty() as $champ => $valeur) {
            $changements[$champ] = ['avant' => $element->getRawOriginal($champ), 'apres' => $element->getAttributes()[$champ] ?? null];
        }

        if ($changements !== []) {
            DB::transaction(function () use ($element, $fiche): void {
                $element->calculerTotal()->save();
                $fiche->recalculerTotaux();
            });

            $this->journal($fiche, $request, 'ligne_modifiee', 'ligne modifiée', [
                'ligne_id' => $element->getKey(),
                'designation' => $element->designation,
                'changements' => $changements,
            ]);
        }

        return response()->json(FicheCommande::pour($fiche->refresh()));
    }

    /**
     * DELETE /api/commandes-fournisseur/{commande}/lignes/{ligne} --- retire une ligne.
     *
     * @param Request $request
     * @param int $commande
     * @param int $ligne
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function destroy(Request $request, int $commande, int $ligne): JsonResponse
    {
        $fiche = CommandeFournisseur::query()->findOrFail($commande);
        $element = $fiche->lignes()->findOrFail($ligne);
        CommandeFournisseurController::exigerBrouillon($fiche);

        DB::transaction(function () use ($element, $fiche): void {
            $element->delete();
            $fiche->recalculerTotaux();
        });

        $this->journal($fiche, $request, 'ligne_retiree', 'ligne retirée', [
            'ligne_id' => $element->getKey(),
            'designation' => $element->designation,
            'quantite' => (string) $element->quantite,
            'prix_unitaire_ht' => (string) $element->prix_unitaire_ht,
        ]);

        return response()->json(FicheCommande::pour($fiche->refresh()));
    }

    /**
     * Règles communes à l'ajout et à la modification.
     *
     * @return array<string, array<int, string>>
     */
    private function regles(): array
    {
        return [
            'designation' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:80'],
            'unite' => ['sometimes', 'nullable', 'string', 'max:20'],
            'prix_unitaire_ht' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'taux_tva' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'ordre' => ['sometimes', 'integer', 'min:0', 'max:32000'],
        ];
    }

    /**
     * @param CommandeFournisseur $commande
     * @param Request $request
     * @param string $evenement
     * @param string $quoi
     * @param array<string, mixed> $proprietes
     * @return void
     */
    private function journal(CommandeFournisseur $commande, Request $request, string $evenement, string $quoi, array $proprietes): void
    {
        activity()
            ->performedOn($commande)
            ->causedBy($request->user())
            ->event($evenement)
            ->withProperties($proprietes)
            ->log(sprintf('Commande %s : %s.', $commande->numero, $quoi));
    }
}
