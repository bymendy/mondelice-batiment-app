<?php

namespace App\Http\Controllers;

use App\Http\Requests\ChangerStatutDevisRequest;
use App\Models\Devis;
use App\Services\Devis\AccesDevis;
use App\Services\Devis\ControleSeuilsDevis;
use App\Services\Devis\ControlesAvantEnvoi;
use App\Services\Devis\EnvoiSuivi;
use App\Services\Devis\ChangementStatutDevis;
use App\Services\Devis\StatutsDevis;
use App\Services\Pdf\ArchiveDevis;
use App\Services\Pdf\MoteurPdfIndisponible;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Envoi d'un devis et changements manuels de statut.
 */
class DevisStatutController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [
            new Middleware('can:devis.envoyer', only: ['envoyer']),
            new Middleware('can:devis.changer_statut_manuel', only: ['changer']),
        ];
    }

    /**
     * Envoie le devis : action humaine explicite. Contrôles : le passage doit
     * être permis et le devis doit avoir au moins une ligne. L'envoi recalcule
     * et fige les totaux, pose la date d'envoi et fait passer l'affaire à
     * « Devis envoyé ».
     *
     * Lot P4 (règles du 10 décembre 2026), dans cet ordre :
     *  1. contrôles avant envoi : un point bloquant refuse l'envoi (422, motif
     *     `controles_bloquants`) ; un avertissement demande une confirmation
     *     (409, motif `confirmation_requise` ; renvoyer avec `confirmation` : true) ;
     *  2. seuils de marge et de remise (contrôle existant) ;
     *  3. le PDF est produit avant tout changement : si le moteur ne répond pas,
     *     l'envoi est refusé (503, code `pdf_indisponible`) et rien n'est modifié ;
     *  4. dans une seule transaction : passage à « envoyé », fichier rangé et
     *     empreinte SHA-256 enregistrée (`envois_documents`).
     *
     * Lot 3.7-B1 (règles du 10 décembre 2026) : envoi suivi. Un lien personnel
     * est créé pour le client, dans la même transaction. L'e-mail est
     * facultatif (`par_email`, `destinataire_email`) : sans choix, il part si
     * le client a une adresse. Il porte le lien seul, sans pièce jointe. Un
     * e-mail en échec n'annule pas l'envoi. La réponse porte `envoi_suivi`
     * (le lien n'est donné que cette fois).
     *
     * @param Request $request
     * @param ChangementStatutDevis $changement
     * @param int $devis
     * @return JsonResponse
     *
     * @throws ValidationException Si le devis ne peut pas être envoyé.
     * @throws \Throwable Si l'enregistrement échoue : la transaction est annulée.
     */
    public function envoyer(Request $request, ChangementStatutDevis $changement, int $devis): JsonResponse
    {
        $fiche = AccesDevis::visibles($request->user())->findOrFail($devis);

        $changement->verifier($fiche, 'envoye');
        if (! $fiche->lignes()->exists()) {
            throw ValidationException::withMessages([
                'lignes' => 'Ajoutez au moins une ligne avant d\'envoyer le devis.',
            ]);
        }

        // Lot 3.7-B1 : destinataire de l'envoi suivi. L'e-mail est facultatif.
        [$destinataire, $parEmail] = EnvoiSuivi::destinataire($fiche, $request->validate([
            'par_email' => ['sometimes', 'boolean'],
            'destinataire_email' => ['sometimes', 'nullable', 'email:rfc', 'max:255'],
        ]));

        // Lot P4 : contrôles avant envoi. Un point bloquant refuse l'envoi ; un
        // avertissement demande une confirmation.
        $controles = app(ControlesAvantEnvoi::class)->pour($fiche, $request->user());
        if ($controles['bloquants'] !== []) {
            return response()->json([
                'message' => sprintf('L\'envoi est impossible : %d point(s) à corriger.', count($controles['bloquants'])),
                'errors' => ['controles' => array_column($controles['bloquants'], 'message')],
                'motif' => 'controles_bloquants',
                'bloquants' => $controles['bloquants'],
                'avertissements' => $controles['avertissements'],
            ], 422);
        }
        if ($controles['avertissements'] !== [] && ! $request->boolean('confirmation')) {
            return response()->json([
                'message' => 'Des points sont à vérifier. Confirmez pour envoyer le devis malgré tout.',
                'motif' => 'confirmation_requise',
                'avertissements' => $controles['avertissements'],
            ], 409);
        }

        app(ControleSeuilsDevis::class)->verifierAvantEnvoi($fiche, $request->user());

        // Lot P4 : le PDF est produit avant tout changement. Moteur en panne : rien n'est envoyé.
        $archive = app(ArchiveDevis::class);
        try {
            $document = $archive->preparer($fiche);
        } catch (MoteurPdfIndisponible $erreur) {
            report($erreur);

            return response()->json([
                'code' => 'pdf_indisponible',
                'message' => 'Le devis n\'a pas été envoyé : le moteur de PDF ne répond pas. Réessayez dans quelques instants.',
            ], 503);
        }

        // Statut, fichier rangé et empreinte : tout passe, ou rien.
        $suivi = app(EnvoiSuivi::class);
        [$envoi, $jeton] = DB::transaction(function () use ($changement, $archive, $suivi, $fiche, $document, $controles, $request, $destinataire, $parEmail): array {
            $changement->appliquer($fiche, 'envoye', $request->user());
            if ($document === null) {
                return [null, null];
            }

            $envoi = $archive->enregistrer($fiche, $document, $request->user(), $controles['avertissements']);

            // Lot 3.7-B1 : le lien personnel du client.
            return [$envoi, $suivi->ouvrir($envoi, $fiche, $parEmail ? $destinataire : null)];
        });

        // Lot 3.7-B1 : l'e-mail part après l'enregistrement. S'il échoue, le devis reste envoyé.
        $lien = $envoi === null ? null : $suivi->expedier($envoi, $fiche, $jeton, $parEmail, $request->user());

        return response()->json(array_merge($this->reponse($fiche), ['envoi_suivi' => $lien]));
    }

    /**
     * Change le statut à la main : négociation, accepté, refusé, annulé.
     *
     * @param ChangerStatutDevisRequest $request
     * @param ChangementStatutDevis $changement
     * @param int $devis
     * @return JsonResponse
     *
     * @throws ValidationException Si le passage n'est pas permis.
     */
    public function changer(ChangerStatutDevisRequest $request, ChangementStatutDevis $changement, int $devis): JsonResponse
    {
        $fiche = AccesDevis::visibles($request->user())->findOrFail($devis);
        $donnees = $request->validated();

        $changement->appliquer($fiche, $donnees['statut'], $request->user(), Arr::only($donnees, ['motif', 'preuve_acceptation']));

        // Tâche 3.9 : le chantier du devis ; `origine` dit si l'acceptation vient de le créer ou de le rattacher.
        return response()->json(array_merge($this->reponse($fiche), [
            'chantier' => \App\Services\Chantiers\ChantierDepuisDevis::resume($fiche, $request->user()),
        ]));
    }

    /**
     * @param Devis $devis
     * @return array<string, mixed>
     */
    private function reponse(Devis $devis): array
    {
        $devis->refresh();

        return array_merge($devis->toArray(), [
            'statut_libelle' => StatutsDevis::libelle((string) $devis->statut),
            'macro_etat' => StatutsDevis::macroEtat((string) $devis->statut),
            // Lot P4 : le document figé à l'envoi, s'il y en a un.
            'document_envoye' => ArchiveDevis::resume(ArchiveDevis::dernier($devis)),
        ], \App\Services\Devis\PropositionsDevis::pour($devis, request()->user()));
    }
}
