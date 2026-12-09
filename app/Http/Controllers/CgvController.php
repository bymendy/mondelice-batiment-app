<?php

namespace App\Http\Controllers;

use App\Models\CgvVersion;
use App\Models\User;
use App\Services\Entreprise\BlocsTexte;
use App\Services\Entreprise\Cgv;
use App\Services\Entreprise\ProfilEntreprise;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Conditions générales de l'entreprise (lot P3b, règles du 9 décembre 2026).
 *
 *  - Lecture : tout utilisateur connecté de l'entreprise.
 *  - Écriture : `parametres.gerer` (Direction, Administratif).
 *  - Chaque enregistrement crée une nouvelle version ; une version ne change plus.
 *  - Une variable inconnue fait refuser l'enregistrement.
 *  - Une version peut être marquée « validée par un juriste » ; la version
 *    suivante repart non validée.
 *  - Tout est journalisé.
 */
class CgvController extends Controller
{
    /** Nombre maximal de clauses, et longueur maximale d'une clause. */
    public const CLAUSES_MAX = 100;

    public const LONGUEUR_MAX = 5000;

    /**
     * GET /api/entreprise/cgv --- la version en vigueur, ses variables et ce qui manque.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->fiche(Cgv::courante(), $request->user()));
    }

    /**
     * PUT /api/entreprise/cgv --- {"clauses": [{"titre": "...", "texte": "...", "public": "tous"}]}
     * Crée la version suivante. Un texte identique à la version en vigueur ne crée rien.
     *
     * @param Request $request
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function update(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('parametres.gerer'), 403);

        $donnees = $request->validate([
            'clauses' => ['required', 'array', 'min:1', 'max:' . self::CLAUSES_MAX],
            'clauses.*.titre' => ['sometimes', 'nullable', 'string'],
            'clauses.*.texte' => ['required', 'string'],
            'clauses.*.public' => ['required', Rule::in(CgvVersion::PUBLICS)],
        ], [
            'clauses.required' => 'Les conditions générales doivent avoir au moins une clause.',
            'clauses.max' => sprintf('Les conditions générales ont %d clauses au plus.', self::CLAUSES_MAX),
            'clauses.*.texte.required' => 'Chaque clause a un texte.',
            'clauses.*.public.required' => 'Chaque clause vise un public : tous, particulier ou professionnel.',
            'clauses.*.public.in' => 'Chaque clause vise un public : tous, particulier ou professionnel.',
        ]);

        $clauses = [];
        foreach (array_values($donnees['clauses']) as $rang => $clause) {
            $titre = BlocsTexte::nettoyer($clause['titre'] ?? null);
            $texte = BlocsTexte::nettoyer($clause['texte']);
            if ($texte === '') {
                throw ValidationException::withMessages(["clauses.$rang.texte" => 'Chaque clause a un texte.']);
            }
            if (mb_strlen($texte) > self::LONGUEUR_MAX || mb_strlen($titre) > 200) {
                throw ValidationException::withMessages(["clauses.$rang.texte" => sprintf('Une clause a %d caractères au plus, et son titre 200.', self::LONGUEUR_MAX)]);
            }
            $clauses[] = ['titre' => $titre === '' ? null : $titre, 'texte' => $texte, 'public' => $clause['public']];
        }

        $inconnues = array_values(array_diff(Cgv::variablesDe($clauses), array_keys(Cgv::VARIABLES)));
        if ($inconnues !== []) {
            throw ValidationException::withMessages([
                'clauses' => sprintf(
                    'Variable inconnue : %s. Variables acceptées : %s.',
                    implode(', ', $inconnues),
                    implode(', ', array_keys(Cgv::VARIABLES))
                ),
            ]);
        }

        return response()->json($this->fiche($this->nouvelleVersion($clauses, $request->user(), false), $request->user()));
    }

    /**
     * POST /api/entreprise/cgv/modele --- crée une version à partir du modèle de départ.
     * Le modèle n'est pas validé par un juriste.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function modele(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('parametres.gerer'), 403);
        $langue = (string) (ProfilEntreprise::entreprise()->langue ?: 'fr');

        return response()->json($this->fiche($this->nouvelleVersion(Cgv::modele($langue), $request->user(), true), $request->user()), 201);
    }

    /**
     * POST /api/entreprise/cgv/validation --- {"juriste": "Maître ...", "date": "2026-12-09"}
     * Marque la version en vigueur « validée par un juriste ».
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function valider(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('parametres.gerer'), 403);
        $donnees = $request->validate([
            'juriste' => ['required', 'string', 'max:200'],
            'date' => ['sometimes', 'nullable', 'date', 'before_or_equal:today'],
        ], [
            'juriste.required' => 'Indiquez le nom du juriste qui a validé ce texte.',
            'date.before_or_equal' => 'La date de validation ne peut pas être dans le futur.',
        ]);

        $version = Cgv::courante();
        abort_if($version === null, 404);

        $version->forceFill([
            'valide_par' => trim($donnees['juriste']),
            'valide_le' => $donnees['date'] ?? now()->toDateString(),
            'validation_notee_par' => $request->user()->getKey(),
        ])->save();

        activity()
            ->performedOn($version)
            ->causedBy($request->user())
            ->event('cgv_validation')
            ->withProperties(['version' => $version->version, 'juriste' => $version->valide_par, 'date' => $version->valide_le->toDateString()])
            ->log(sprintf('Conditions générales, version %d : validation par %s notée.', $version->version, $version->valide_par));

        return response()->json($this->fiche($version, $request->user()));
    }

    /**
     * DELETE /api/entreprise/cgv/validation --- retire la marque de la version en vigueur.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function retirerValidation(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('parametres.gerer'), 403);
        $version = Cgv::courante();
        abort_if($version === null, 404);

        if ($version->valide_par !== null) {
            $juriste = $version->valide_par;
            $version->forceFill(['valide_par' => null, 'valide_le' => null, 'validation_notee_par' => null])->save();
            activity()
                ->performedOn($version)
                ->causedBy($request->user())
                ->event('cgv_validation')
                ->withProperties(['version' => $version->version, 'juriste' => $juriste, 'retiree' => true])
                ->log(sprintf('Conditions générales, version %d : validation retirée.', $version->version));
        }

        return response()->json($this->fiche($version, $request->user()));
    }

    /**
     * GET /api/entreprise/cgv/versions --- toutes les versions, de la plus récente à la plus ancienne.
     *
     * @return JsonResponse
     */
    public function versions(): JsonResponse
    {
        $versions = CgvVersion::query()->orderByDesc('version')->get();
        $auteurs = User::query()->whereIn('id', $versions->pluck('cree_par')->filter()->unique())->pluck('name', 'id');

        return response()->json(['versions' => $versions->map(fn (CgvVersion $version): array => [
            'version' => $version->version,
            'cree_le' => $version->created_at?->toIso8601String(),
            'cree_par' => $version->cree_par === null ? null : ($auteurs[$version->cree_par] ?? null),
            'nombre_de_clauses' => count($version->clauses ?? []),
            'validee' => $this->validation($version),
        ])->values()->all()]);
    }

    /**
     * GET /api/entreprise/cgv/versions/{version} --- le texte d'une version, tel qu'il a été écrit.
     *
     * @param Request $request
     * @param int $version
     * @return JsonResponse
     */
    public function version(Request $request, int $version): JsonResponse
    {
        return response()->json($this->fiche(CgvVersion::query()->where('version', $version)->firstOrFail(), $request->user()));
    }

    /**
     * @param list<array{titre: string|null, texte: string, public: string}> $clauses
     * @param User $auteur
     * @param bool $depuisModele
     * @return CgvVersion La nouvelle version, ou la version en vigueur si le texte est le même.
     */
    private function nouvelleVersion(array $clauses, User $auteur, bool $depuisModele): CgvVersion
    {
        return DB::transaction(function () use ($clauses, $auteur, $depuisModele): CgvVersion {
            // Un seul numéro de version à la fois par entreprise, même si deux demandes arrivent ensemble.
            DB::select('select pg_advisory_xact_lock(hashtext(?))', [tenant()->getTenantKey() . '|cgv']);

            $courante = Cgv::courante();
            if ($courante !== null && $courante->clauses === $clauses) {
                return $courante;
            }

            $version = CgvVersion::create([
                'version' => ($courante?->version ?? 0) + 1,
                'clauses' => $clauses,
                'cree_par' => $auteur->getKey(),
            ]);

            activity()
                ->performedOn($version)
                ->causedBy($auteur)
                ->event('cgv_version')
                ->withProperties(['version' => $version->version, 'nombre_de_clauses' => count($clauses), 'depuis_modele' => $depuisModele])
                ->log(sprintf('Conditions générales : version %d créée%s.', $version->version, $depuisModele ? ' à partir du modèle de départ' : ''));

            return $version;
        });
    }

    /**
     * @param CgvVersion $version
     * @return array{juriste: string, date: string|null}|null
     */
    private function validation(CgvVersion $version): ?array
    {
        return $version->valide_par === null ? null : ['juriste' => $version->valide_par, 'date' => $version->valide_le?->toDateString()];
    }

    /**
     * @param CgvVersion|null $version Rien si l'entreprise n'a pas encore de conditions générales.
     * @param User $utilisateur
     * @return array<string, mixed>
     */
    private function fiche(?CgvVersion $version, User $utilisateur): array
    {
        $clauses = $version?->clauses ?? [];
        $valeurs = Cgv::valeurs(ProfilEntreprise::entreprise(), ProfilEntreprise::conditions());
        $utilisees = Cgv::variablesDe($clauses);

        $variables = [];
        foreach (Cgv::VARIABLES as $nom => $description) {
            $duDevis = in_array($nom, Cgv::DU_DEVIS, true);
            $variables[] = [
                'nom' => $nom,
                'description' => $description,
                'valeur' => $valeurs[$nom],
                'du_devis' => $duDevis,
                'utilisee' => in_array($nom, $utilisees, true),
                'manquante' => ! $duDevis && $valeurs[$nom] === null && in_array($nom, $utilisees, true),
            ];
        }

        return [
            'version' => $version?->version,
            'cree_le' => $version?->created_at?->toIso8601String(),
            'validee' => $version === null ? null : $this->validation($version),
            'en_vigueur' => $version !== null && $version->version === Cgv::courante()?->version,
            'clauses' => $clauses,
            'variables' => $variables,
            'variables_manquantes' => array_values(array_column(array_filter($variables, fn (array $v): bool => $v['manquante']), 'nom')),
            'publics' => CgvVersion::PUBLICS,
            'modifiable' => $utilisateur->can('parametres.gerer'),
        ];
    }
}
