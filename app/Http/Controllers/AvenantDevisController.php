<?php

namespace App\Http\Controllers;

use App\Models\Devis;
use App\Services\Devis\AccesDevis;
use App\Services\Devis\StatutsDevis;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Création d'un avenant (lot D5, décisions du 20 novembre 2026).
 *
 *  - Seul un devis accepté reçoit un avenant ; un avenant se rattache toujours
 *    au devis d'origine, jamais à un autre avenant.
 *  - L'avenant part vide : il ne porte que les changements (travaux en plus,
 *    travaux en moins en quantité négative). Il reprend du devis d'origine le
 *    client, l'adresse du chantier, l'affaire et la portée.
 *  - Numéro : `<numéro du devis d'origine>-A<rang>`. Le rang est donné à la
 *    création et n'est jamais réutilisé. Plusieurs avenants peuvent coexister.
 *  - L'avenant ne crée pas d'affaire et ne déplace pas celle du devis d'origine.
 *  - Décisions du 3 décembre 2026 : l'avenant peut reprendre le contenu d'un
 *    autre avenant du même devis d'origine (`copier_avenant_id`). Il reste
 *    rattaché au devis d'origine ; l'avenant copié n'est jamais modifié. Si
 *    celui-ci est encore en cours, une confirmation est demandée (409) : les
 *    deux pourraient être acceptés et s'ajouter tous les deux au marché.
 * Il suit ensuite le cycle de vie et les contrôles d'un devis.
 */
class AvenantDevisController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [new Middleware('can:devis.creer_avenant')];
    }

    /**
     * @param Request $request Champs facultatifs : `titre`, `notes`, `validite_jours`,
     *                         `copier_avenant_id` (avenant du même devis à recopier), `confirmation`.
     * @param int $devis Le devis d'origine.
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function store(Request $request, int $devis): JsonResponse
    {
        $origine = AccesDevis::visibles($request->user())->findOrFail($devis);

        if ($origine->devis_parent_id !== null) {
            throw ValidationException::withMessages([
                'devis' => 'Un avenant se rattache au devis d\'origine, pas à un autre avenant.',
            ]);
        }
        if ((string) $origine->statut !== 'accepte') {
            throw ValidationException::withMessages([
                'devis' => 'Seul un devis accepté peut recevoir un avenant.',
            ]);
        }

        $donnees = $request->validate([
            'titre' => ['sometimes', 'nullable', 'string', 'max:200'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'validite_jours' => ['sometimes', 'integer', 'between:1,365'],
            'copier_avenant_id' => ['sometimes', 'nullable', 'integer'],
            'confirmation' => ['sometimes', 'boolean'],
        ]);
        $auteur = $request->user();

        // Avenant à recopier : un avenant du même devis d'origine, visible de l'utilisateur.
        $source = null;
        if (! empty($donnees['copier_avenant_id'])) {
            $source = AccesDevis::visibles($auteur)
                ->where('devis_parent_id', $origine->getKey())
                ->find((int) $donnees['copier_avenant_id']);

            if ($source === null) {
                throw ValidationException::withMessages([
                    'copier_avenant_id' => 'Cet avenant est introuvable parmi les avenants de ce devis.',
                ]);
            }

            $enCours = in_array((string) $source->statut, array_merge(StatutsDevis::BROUILLON, StatutsDevis::ENVOYE), true);
            if ($enCours && ! $request->boolean('confirmation')) {
                return response()->json([
                    'message' => sprintf(
                        'L\'avenant %s est encore en cours. Si les deux avenants sont acceptés, ils s\'ajouteront tous les deux au montant du marché. Confirmez pour créer la copie.',
                        $source->numero
                    ),
                    'confirmation_requise' => true,
                    'avenant' => [
                        'id' => $source->getKey(),
                        'numero' => $source->numero,
                        'titre' => $source->titre,
                        'statut' => (string) $source->statut,
                        'statut_libelle' => StatutsDevis::libelle((string) $source->statut),
                        'total_ht' => (float) $source->total_ht,
                    ],
                ], 409);
            }
        }

        $avenant = DB::transaction(function () use ($origine, $donnees, $auteur, $source): Devis {
            // Un seul rang à la fois par devis d'origine, même si deux demandes arrivent ensemble.
            DB::select('select pg_advisory_xact_lock(hashtext(?))', [$origine->tenant_id . '|avenants|' . $origine->getKey()]);

            $rang = ((int) Devis::withTrashed()->where('devis_parent_id', $origine->getKey())->max('rang_avenant')) + 1;
            $reference = $origine->numero ?? 'DEVIS-' . $origine->getKey();

            $avenant = new Devis([
                'client_id' => $origine->client_id,
                'opportunite_id' => $origine->opportunite_id,
                'adresse_chantier_id' => $origine->adresse_chantier_id,
                'titre' => ($donnees['titre'] ?? null) ?: sprintf('Avenant n° %d au devis %s', $rang, $reference),
                'portee' => $origine->portee,
                'auteur_id' => $auteur->getKey(),
                'date_devis' => now()->toDateString(),
                'validite_jours' => $donnees['validite_jours'] ?? ($source?->validite_jours ?: 30),
                // Même client, même chantier : les notes de l'avenant copié suivent, sauf si d'autres sont saisies.
                'notes' => array_key_exists('notes', $donnees) ? $donnees['notes'] : $source?->notes,
            ]);
            $avenant->date_expiration = $avenant->date_devis->copy()->addDays($avenant->validite_jours);
            $avenant->forceFill([
                'devis_parent_id' => $origine->getKey(),
                'rang_avenant' => $rang,
                'numero' => $reference . '-A' . $rang,
            ]);
            $avenant->save();

            if ($source === null) {
                app(\App\Services\Devis\ParametresDevis::class)->creer($avenant);
            } else {
                // Copie indépendante : paramètres, lots, lignes, sous-détails et remises, sans lien entre les lignes.
                app(\App\Services\Devis\VersionsDevis::class)->copierContenu($source, $avenant, false);
                $avenant->recalculerTotaux();
            }

            return $avenant;
        });

        activity()
            ->performedOn($avenant)
            ->causedBy($auteur)
            ->event('created')
            ->withProperties(array_filter([
                'devis_origine_id' => $origine->getKey(),
                'devis_origine' => $origine->numero,
                'rang' => $avenant->rang_avenant,
                'copie_de' => $source?->getKey(),
                'numero_copie' => $source?->numero,
            ], fn ($valeur): bool => $valeur !== null))
            ->log($source === null
                ? sprintf('Avenant %s créé sur le devis %s.', $avenant->numero, $origine->numero)
                : sprintf('Avenant %s créé sur le devis %s, à partir de l\'avenant %s.', $avenant->numero, $origine->numero, $source->numero));

        $avenant->refresh();

        return response()->json(array_merge($avenant->toArray(), [
            'statut_libelle' => StatutsDevis::libelle((string) $avenant->statut),
            'macro_etat' => StatutsDevis::macroEtat((string) $avenant->statut),
            'devis_origine' => [
                'id' => $origine->getKey(),
                'numero' => $origine->numero,
                'titre' => $origine->titre,
                'statut' => (string) $origine->statut,
            ],
            'copie_de' => $source === null ? null : ['id' => $source->getKey(), 'numero' => $source->numero],
        ]), 201);
    }
}
