<?php

namespace App\Http\Controllers;

use App\Services\Devis\AccesDevis;
use App\Services\Devis\StatutsDevis;
use App\Services\Pdf\ArchiveDevis;
use App\Services\Pdf\DocumentDevis;
use App\Services\Pdf\MoteurGotenberg;
use App\Services\Pdf\MoteurPdf;
use App\Services\Pdf\MoteurPdfIndisponible;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use RuntimeException;

/**
 * PDF d'un devis ou d'un avenant (lot P2, règles du 6 décembre 2026).
 *
 *  - Permission : devis.voir ; le devis doit être visible de l'utilisateur
 *    (un devis privé d'un autre est introuvable).
 *  - Tant que le devis n'est pas envoyé, le PDF est produit à la demande, à
 *    partir du devis tel qu'il est à cet instant, et la page porte la marque
 *    « Brouillon ». Ce PDF n'est pas gardé.
 *  - Lot P4 : une fois le devis envoyé, c'est le document figé à l'envoi qui
 *    est servi, après contrôle de son empreinte SHA-256. Si le fichier manque
 *    ou a changé, l'application le dit (erreur 500) et ne le refabrique pas.
 *  - Un devis envoyé avant le lot P4 n'a pas de document figé : son PDF est
 *    encore produit à la demande.
 *  - Si le moteur de PDF ne répond pas : erreur 503, avec un message clair.
 */
class DevisPdfController extends Controller implements HasMiddleware
{
    /**
     * @return array<int, Middleware>
     */
    public static function middleware(): array
    {
        return [new Middleware('can:devis.voir')];
    }

    /**
     * GET /api/devis/{devis}/pdf
     *
     * @param Request $request
     * @param int $devis
     * @return Response|JsonResponse
     */
    public function show(Request $request, int $devis): Response|JsonResponse
    {
        $modele = AccesDevis::visibles($request->user())->findOrFail($devis);

        // Lot P4 : le document figé à l'envoi, s'il existe.
        $envoi = in_array((string) $modele->statut, StatutsDevis::BROUILLON, true) ? null : ArchiveDevis::dernier($modele);
        if ($envoi !== null) {
            $fige = ArchiveDevis::lire($envoi);
            if ($fige === null) {
                report(new RuntimeException(sprintf('Document figé illisible ou modifié : envoi %d, devis %d.', $envoi->getKey(), $modele->getKey())));

                return response()->json([
                    'code' => 'document_fige_illisible',
                    'message' => 'Le document envoyé est introuvable ou a été modifié : il ne peut pas être affiché. Prévenez l\'administrateur.',
                ], 500);
            }

            return response($fige, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="' . $envoi->nom_fichier . '"',
                'Cache-Control' => 'private, no-store',
                'X-Document-Fige' => '1',
                'X-Document-Empreinte' => $envoi->empreinte,
            ]);
        }

        $modele->load(['client.adresses', 'adresseChantier', 'parent', 'lots', 'lignes', 'deductions']);

        $document = DocumentDevis::courant();
        $pages = $document->pages($modele);

        // Le moteur se remplace sans toucher au reste : il suffit de lier une autre classe à MoteurPdf.
        $moteur = app()->bound(MoteurPdf::class) ? app(MoteurPdf::class) : new MoteurGotenberg();

        try {
            $pdf = $moteur->rendre($pages['corps'], $pages['pied']);
        } catch (MoteurPdfIndisponible $erreur) {
            report($erreur);

            return response()->json([
                'code' => 'pdf_indisponible',
                'message' => 'Le PDF ne peut pas être produit pour le moment : le moteur de PDF ne répond pas. Réessayez dans quelques instants.',
            ], 503);
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $document->nomDeFichier($modele) . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
