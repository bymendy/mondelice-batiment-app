<?php

namespace App\Http\Controllers;

use App\Services\Devis\AccesDevis;
use App\Services\Pdf\DocumentDevis;
use App\Services\Pdf\MoteurGotenberg;
use App\Services\Pdf\MoteurPdf;
use App\Services\Pdf\MoteurPdfIndisponible;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * PDF d'un devis ou d'un avenant (lot P2, règles du 6 décembre 2026).
 *
 *  - Permission : devis.voir ; le devis doit être visible de l'utilisateur
 *    (un devis privé d'un autre est introuvable).
 *  - Le PDF est produit à la demande, à partir du devis tel qu'il est à cet
 *    instant. Il n'est pas gardé : le PDF figé viendra à l'envoi (lot P4).
 *  - Tant que le devis n'est pas envoyé, la page porte la marque « Brouillon ».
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
