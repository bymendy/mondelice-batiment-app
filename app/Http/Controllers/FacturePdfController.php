<?php

namespace App\Http\Controllers;

use App\Models\Facture;
use App\Services\Pdf\DocumentFacture;
use App\Services\Pdf\MoteurGotenberg;
use App\Services\Pdf\MoteurPdf;
use App\Services\Pdf\MoteurPdfIndisponible;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Le PDF d'une facture (tâche 3.14, lot D1, règles du 27 décembre 2026).
 *
 * Le droit est celui de voir les factures. Une facture d'une autre
 * entreprise est introuvable. Un brouillon s'imprime avec la marque
 * « Brouillon », sans numéro.
 *
 * Dans ce lot, le PDF est refait à chaque demande à partir de la facture,
 * qui est figée depuis sa validation. L'original figé avec son empreinte
 * est le lot D2.
 */
class FacturePdfController extends Controller
{
    /**
     * GET /api/factures/{facture}/pdf --- le PDF de la facture.
     *
     * @param Request $request
     * @param int $facture
     * @return Response|JsonResponse
     */
    public function show(Request $request, int $facture): Response|JsonResponse
    {
        abort_unless($request->user()->can('factures.voir'), 403);

        $modele = Facture::query()
            ->with(['chantier.adresseChantier', 'devis', 'client.adresses', 'situation', 'factureOrigine'])
            ->findOrFail($facture);

        $document = DocumentFacture::courant();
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
