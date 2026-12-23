<?php

namespace App\Http\Controllers;

use App\Services\Devis\AccesDevis;
use App\Services\Entreprise\BlocsTexte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;

/**
 * Textes d'un devis, imprimés sur son PDF (lot P3a, règles du 8 décembre 2026) :
 *
 *  - commentaire au client (2 000 caractères au plus), distinct des notes
 *    internes, qui ne sont jamais imprimées ;
 *  - affichage de « Nos engagements » et des mentions libres de l'entreprise ;
 *  - gestion des déchets : quantité estimée, unité (m3, tonne, kg), coût
 *    estimé, et texte propre à ce devis (vide : celui de l'entreprise) ;
 *  - lot P3b : acompte propre à ce devis (vide : celui de l'entreprise ; zéro :
 *    pas d'acompte), et choix de joindre ou non les conditions générales.
 *
 * Permission : devis.modifier, sur un devis visible et encore modifiable.
 * Le coût des déchets est une information : il n'entre pas dans les totaux.
 */
class DevisTextesController extends Controller implements HasMiddleware
{
    /** Champs réglables, dans l'ordre de la réponse. */
    public const CHAMPS = [
        'commentaire_client', 'engagements_visible', 'mentions_libres_visible',
        'dechets_quantite', 'dechets_unite', 'dechets_cout_ht', 'dechets_texte',
        'acompte_pct', 'cgv_jointes',
        // Tâche 3.14, lot C : la retenue de garantie du devis (0 : pas de retenue) et son type de marché.
        'retenue_garantie_pct', 'type_marche',
    ];

    public const UNITES_DECHETS = ['m3', 'tonne', 'kg'];

    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [new Middleware('can:devis.modifier')];
    }

    /**
     * PUT /api/devis/{devis}/textes --- seuls les champs envoyés changent.
     *
     * @param Request $request
     * @param int $devis
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function update(Request $request, int $devis): JsonResponse
    {
        $fiche = AccesDevis::visibles($request->user())->findOrFail($devis);
        AccesDevis::exigerModifiable($fiche);

        $donnees = $request->validate([
            'commentaire_client' => ['sometimes', 'nullable', 'string'],
            'engagements_visible' => ['sometimes', 'boolean'],
            'mentions_libres_visible' => ['sometimes', 'boolean'],
            'dechets_quantite' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'dechets_unite' => ['sometimes', 'nullable', 'in:' . implode(',', self::UNITES_DECHETS)],
            'dechets_cout_ht' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'dechets_texte' => ['sometimes', 'nullable', 'string'],
            'acompte_pct' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            'cgv_jointes' => ['sometimes', 'boolean'],
            'retenue_garantie_pct' => ['sometimes', 'numeric', 'between:0,5'],
            'type_marche' => ['sometimes', 'in:prive,public'],
        ]);
        // Un avenant suit le devis d'origine : sa retenue et son type de marché ne se règlent pas à part.
        foreach (['retenue_garantie_pct', 'type_marche'] as $champ) {
            if ($fiche->devis_parent_id !== null && array_key_exists($champ, $donnees)) {
                throw ValidationException::withMessages([$champ => 'Un avenant suit le devis d\'origine : ce réglage se fait sur le devis d\'origine, avant sa signature.']);
            }
        }

        foreach (['commentaire_client' => 2000, 'dechets_texte' => 4000] as $champ => $maximum) {
            if (array_key_exists($champ, $donnees)) {
                // Le mot d'introduction au client accepte la mise en forme ; le texte des déchets reste du texte simple.
                $riche = $champ === 'commentaire_client';
                $texte = $riche ? \App\Support\TexteEnrichi::nettoyer($donnees[$champ]) : BlocsTexte::nettoyer($donnees[$champ]);
                if (($riche ? \App\Support\TexteEnrichi::longueur($texte) : mb_strlen($texte)) > $maximum || strlen($texte) > \App\Support\TexteEnrichi::TAILLE_MAX) {
                    throw ValidationException::withMessages([$champ => sprintf('Ce texte dépasse %d caractères.', $maximum)]);
                }
                $donnees[$champ] = $texte === '' ? null : $texte;
            }
        }

        foreach (['engagements_visible', 'mentions_libres_visible', 'cgv_jointes'] as $champ) {
            if (array_key_exists($champ, $donnees)) {
                $donnees[$champ] = filter_var($donnees[$champ], FILTER_VALIDATE_BOOLEAN);
            }
        }

        $fiche->forceFill($donnees);
        // Une quantité se donne toujours avec son unité.
        if ($fiche->dechets_quantite !== null && $fiche->dechets_unite === null) {
            throw ValidationException::withMessages(['dechets_unite' => 'Indiquez l\'unité de la quantité de déchets (m3, tonne ou kg).']);
        }
        if ($fiche->dechets_quantite === null) {
            $fiche->dechets_unite = null;
        }

        $modifies = array_keys($fiche->getDirty());
        if ($modifies !== []) {
            $fiche->save();
            activity()
                ->performedOn($fiche)
                ->causedBy($request->user())
                ->event('textes_devis')
                ->withProperties(['champs' => $modifies])
                ->log(sprintf('Devis %s : textes du document modifiés.', $fiche->numero));
        }

        $fiche->refresh();
        $reponse = [];
        foreach (self::CHAMPS as $champ) {
            $reponse[$champ] = $fiche->getAttribute($champ);
        }
        foreach (['dechets_quantite', 'dechets_cout_ht', 'acompte_pct', 'retenue_garantie_pct'] as $champ) {
            $reponse[$champ] = $reponse[$champ] === null ? null : (float) $reponse[$champ];
        }

        return response()->json($reponse);
    }
}
