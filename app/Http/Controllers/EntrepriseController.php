<?php

namespace App\Http\Controllers;

use App\Models\ConditionsReglement;
use App\Models\Devis;
use App\Models\Entreprise;
use App\Services\Entreprise\ProfilEntreprise;
use App\Support\IdentifiantsLegaux;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Profil de l'entreprise (lot P1, décisions du 4 décembre 2026).
 *
 *  - Lecture : tout utilisateur connecté de l'entreprise (ces mentions sont
 *    imprimées sur chaque devis). L'IBAN n'est donné en entier qu'avec
 *    `parametres.gerer`.
 *  - Modification : `parametres.gerer` (Direction, Administratif).
 *  - Contrôles selon le pays : SIRET, code APE, code postal et numéro de TVA
 *    pour la France ; saisie libre pour un autre pays, en attendant son étude.
 *  - La monnaie ne se change plus dès qu'un devis existe.
 *  - Chaque modification est écrite au journal ; l'IBAN y est masqué.
 */
class EntrepriseController extends Controller
{
    /**
     * GET /api/entreprise
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json(ProfilEntreprise::fiche($request->user()));
    }

    /**
     * PUT /api/entreprise --- seuls les champs envoyés sont modifiés.
     *
     * @param Request $request
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function update(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('parametres.gerer'), 403);

        foreach (['pays', 'monnaie'] as $champ) {
            if (is_string($request->input($champ))) {
                $request->merge([$champ => strtoupper(trim($request->input($champ)))]);
            }
        }
        // En France, les identifiants sont nettoyés (espaces, points, tirets). Ailleurs, ils restent tels que saisis.
        $pays = is_string($request->input('pays')) ? $request->input('pays') : ProfilEntreprise::entreprise()->pays;
        if ($pays === 'FR') {
            foreach (['identifiant', 'tva_intracom', 'code_ape'] as $champ) {
                if (is_string($request->input($champ))) {
                    $request->merge([$champ => IdentifiantsLegaux::nettoyer($request->input($champ)) ?: null]);
                }
            }
        }

        $donnees = $request->validate([
            'raison_sociale' => ['sometimes', 'nullable', 'string', 'max:200'],
            'forme_juridique' => ['sometimes', 'nullable', 'string', 'max:80'],
            'capital' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'adresse' => ['sometimes', 'nullable', 'string', 'max:255'],
            'code_postal' => ['sometimes', 'nullable', 'string', 'max:20'],
            'ville' => ['sometimes', 'nullable', 'string', 'max:120'],
            'pays' => ['sometimes', 'required', 'string', 'regex:/^[A-Z]{2}$/'],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'telephone_2' => ['sometimes', 'nullable', 'string', 'max:40'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'site_web' => ['sometimes', 'nullable', 'string', 'max:255'],
            'identifiant' => ['sometimes', 'nullable', 'string', 'max:40'],
            'registre' => ['sometimes', 'nullable', 'string', 'max:120'],
            'code_ape' => ['sometimes', 'nullable', 'string', 'max:10'],
            'tva_intracom' => ['sometimes', 'nullable', 'string', 'max:30'],
            'regime_tva' => ['sometimes', 'required', Rule::in(Entreprise::REGIMES_TVA)],
            'monnaie' => ['sometimes', 'required', 'string', 'regex:/^[A-Z]{3}$/'],
            'fuseau' => ['sometimes', 'required', 'timezone'],
            'langue' => ['sometimes', 'required', 'string', 'regex:/^[a-z]{2}$/'],
            'mediateur_nom' => ['sometimes', 'nullable', 'string', 'max:200'],
            'mediateur_site' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mediateur_adresse' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $entreprise = ProfilEntreprise::entreprise();
        $avant = $entreprise->only(Entreprise::CHAMPS);
        $entreprise->fill($donnees);

        $this->verifierMonnaie($entreprise, $avant['monnaie'] ?? 'EUR');
        if ($entreprise->pays === 'FR') {
            $this->verifierFrance($entreprise);
        }

        $modifies = $this->champsModifies($avant, $entreprise->only(Entreprise::CHAMPS));
        $entreprise->save();

        if ($modifies !== []) {
            activity()
                ->performedOn($entreprise)
                ->causedBy($request->user())
                ->event('profil_entreprise')
                ->withProperties([
                    'champs' => $modifies,
                    'avant' => array_intersect_key($avant, array_flip($modifies)),
                    'apres' => $entreprise->only($modifies),
                ])
                ->log('Profil de l\'entreprise modifié : ' . implode(', ', $modifies) . '.');
        }

        return response()->json(ProfilEntreprise::fiche($request->user()));
    }

    /**
     * PUT /api/entreprise/conditions-reglement --- seuls les champs envoyés sont modifiés.
     *
     * @param Request $request
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function conditions(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('parametres.gerer'), 403);

        foreach (['iban', 'bic'] as $champ) {
            if (is_string($request->input($champ))) {
                $request->merge([$champ => IdentifiantsLegaux::nettoyer($request->input($champ)) ?: null]);
            }
        }

        $donnees = $request->validate([
            'modes' => ['sometimes', 'nullable', 'array'],
            'modes.*' => ['string', 'distinct', Rule::in(ConditionsReglement::MODES)],
            'iban' => ['sometimes', 'nullable', 'string', 'max:34'],
            'bic' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/'],
            'ordre_cheque' => ['sometimes', 'nullable', 'string', 'max:200'],
            'delai_jours' => ['sometimes', 'nullable', 'integer', 'between:0,365'],
            'type_delai' => ['sometimes', 'required', Rule::in(ConditionsReglement::TYPES_DELAI)],
            'taux_penalites' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            'indemnite_recouvrement' => ['sometimes', 'nullable', 'numeric', 'between:0,9999'],
            'mention_escompte' => ['sometimes', 'nullable', 'string', 'max:255'],
            'acompte_pct' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            // Tâche 3.14, lot C : le plafond de 5 % est celui de la loi du 16 juillet 1971.
            'retenue_garantie_pct' => ['sometimes', 'nullable', 'numeric', 'between:0,5'],
            'retenue_garantie_base' => ['sometimes', 'required', Rule::in(['ht', 'ttc'])],
            'indice_revision' => ['sometimes', 'nullable', 'string', 'max:200'],
            'delai_paiement_acompte' => ['sometimes', 'nullable', 'string', 'max:200'],
            'majoration_impaye_pct' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            'indemnite_annulation_pct' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            'tribunal_competent' => ['sometimes', 'nullable', 'string', 'max:200'],
            'tarif_regie' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        if (! empty($donnees['iban']) && ! IdentifiantsLegaux::ibanValide($donnees['iban'])) {
            throw ValidationException::withMessages(['iban' => 'Cet IBAN n\'est pas valide (longueur ou clé de contrôle).']);
        }

        $conditions = ProfilEntreprise::conditions();
        $avant = $conditions->only(ConditionsReglement::CHAMPS);
        $conditions->fill($donnees);
        $modifies = $this->champsModifies($avant, $conditions->only(ConditionsReglement::CHAMPS));
        $conditions->save();

        if ($modifies !== []) {
            // L'IBAN n'est jamais écrit en entier dans le journal.
            $masquer = function (array $valeurs): array {
                if (array_key_exists('iban', $valeurs)) {
                    $valeurs['iban'] = ConditionsReglement::masquer($valeurs['iban']);
                }

                return $valeurs;
            };

            activity()
                ->performedOn($conditions)
                ->causedBy($request->user())
                ->event('conditions_reglement')
                ->withProperties([
                    'champs' => $modifies,
                    'avant' => $masquer(array_intersect_key($avant, array_flip($modifies))),
                    'apres' => $masquer($conditions->only($modifies)),
                ])
                ->log('Conditions de règlement modifiées : ' . implode(', ', $modifies) . '.');
        }

        return response()->json(ProfilEntreprise::fiche($request->user()));
    }

    /**
     * Champs dont la valeur a réellement changé (un nombre « 1000 » et « 1000.00 » sont égaux).
     *
     * @param array<string, mixed> $avant
     * @param array<string, mixed> $apres
     * @return list<string>
     */
    private function champsModifies(array $avant, array $apres): array
    {
        $forme = function (mixed $valeur): ?string {
            if ($valeur === null || $valeur === '') {
                return null;
            }
            if (is_array($valeur)) {
                return json_encode(array_values($valeur));
            }

            return (string) $valeur;
        };
        // Champs numériques : comparés comme des nombres.
        $nombres = ['capital', 'delai_jours', 'taux_penalites', 'indemnite_recouvrement', 'acompte_pct', 'retenue_garantie_pct'];
        $nombre = fn (mixed $valeur): ?float => $valeur === null || $valeur === '' ? null : (float) $valeur;

        $modifies = [];
        foreach ($apres as $champ => $valeur) {
            $ancien = $avant[$champ] ?? null;
            $change = in_array($champ, $nombres, true)
                ? $nombre($valeur) !== $nombre($ancien)
                : $forme($valeur) !== $forme($ancien);
            if ($change) {
                $modifies[] = $champ;
            }
        }

        return $modifies;
    }

    /**
     * La monnaie ne change plus dès qu'un devis existe : les montants déjà
     * saisis changeraient de sens.
     *
     * @param Entreprise $entreprise
     * @param string $avant Monnaie avant la demande.
     * @return void
     *
     * @throws ValidationException
     */
    private function verifierMonnaie(Entreprise $entreprise, string $avant): void
    {
        if ($entreprise->monnaie !== $avant && Devis::withTrashed()->exists()) {
            throw ValidationException::withMessages([
                'monnaie' => 'La monnaie ne peut plus être changée : des devis existent déjà dans la monnaie actuelle (' . $avant . ').',
            ]);
        }
    }

    /**
     * Contrôles propres à la France, sur le profil tel qu'il serait enregistré.
     *
     * @param Entreprise $entreprise
     * @return void
     *
     * @throws ValidationException
     */
    private function verifierFrance(Entreprise $entreprise): void
    {
        $erreurs = [];
        $siret = (string) $entreprise->identifiant;

        if ($entreprise->code_postal !== null && preg_match('/^\d{5}$/', (string) $entreprise->code_postal) !== 1) {
            $erreurs['code_postal'] = 'En France, le code postal compte 5 chiffres.';
        }
        if ($siret !== '' && ! IdentifiantsLegaux::siretValide($siret)) {
            $erreurs['identifiant'] = 'Ce SIRET n\'est pas valide : 14 chiffres attendus, avec une clé de contrôle correcte.';
        }
        if ($entreprise->code_ape !== null && preg_match('/^\d{4}[A-Z]$/', (string) $entreprise->code_ape) !== 1) {
            $erreurs['code_ape'] = 'Le code APE compte 4 chiffres et 1 lettre (par exemple 4120A).';
        }
        if ($entreprise->tva_intracom !== null) {
            $tva = (string) $entreprise->tva_intracom;
            if (preg_match('/^FR[0-9A-Z]{2}\d{9}$/', $tva) !== 1) {
                $erreurs['tva_intracom'] = 'Le numéro de TVA français s\'écrit FR, 2 caractères de clé, puis les 9 chiffres du SIREN.';
            } elseif (! isset($erreurs['identifiant']) && $siret !== '' && $tva !== IdentifiantsLegaux::tvaFrancaise($siret)) {
                $erreurs['tva_intracom'] = 'Ce numéro de TVA ne correspond pas au SIRET. Numéro attendu : ' . IdentifiantsLegaux::tvaFrancaise($siret) . '.';
            }
        }

        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }
    }
}
