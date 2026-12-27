<?php

namespace App\Http\Controllers;

use App\Models\Facture;
use App\Services\Pdf\ArchiveFacture;
use App\Services\Pdf\DocumentFacture;
use App\Services\Pdf\MoteurGotenberg;
use App\Services\Pdf\MoteurPdf;
use App\Services\Pdf\MoteurPdfIndisponible;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Les PDF d'une facture (tâche 3.14, lots D1 et D2, règles du 27 décembre 2026).
 *
 * Le droit est celui de voir les factures. Une facture d'une autre
 * entreprise est introuvable.
 *
 *  - Un brouillon s'imprime avec la marque « Brouillon », sans numéro. Il
 *    est refait à chaque demande et n'est jamais figé.
 *  - Une facture émise, ou un avoir, a un original figé (lot D2) : il est
 *    fabriqué à la première demande réussie, puis c'est ce fichier qui est
 *    servi. Il ne change plus.
 *  - L'état des règlements est un second document, refait à chaque demande.
 *    Il ne remplace pas la facture.
 */
class FacturePdfController extends Controller
{
    /**
     * GET /api/factures/{facture}/pdf --- le PDF de la facture.
     *
     * @param Request $request
     * @param int $facture
     * @param ArchiveFacture $archive
     * @return Response|JsonResponse
     */
    public function show(Request $request, int $facture, ArchiveFacture $archive): Response|JsonResponse
    {
        abort_unless($request->user()->can('factures.voir'), 403);

        $modele = Facture::query()
            ->with(['chantier.adresseChantier', 'devis', 'client.adresses', 'situation', 'factureOrigine'])
            ->findOrFail($facture);

        // Un brouillon : refait à chaque demande, jamais figé.
        if ((string) $modele->statut === Facture::BROUILLON) {
            $document = DocumentFacture::courant();

            return $this->rendre($document->pages($modele), $document->nomDeFichier($modele));
        }

        // Lot D2 : l'original figé. Il est fabriqué ici s'il n'existe pas encore.
        try {
            $original = $archive->figer($modele, $request->user());
        } catch (MoteurPdfIndisponible $erreur) {
            report($erreur);

            return $this->indisponible();
        }

        $fige = ArchiveFacture::lire($original);
        if ($fige === null) {
            report(new RuntimeException(sprintf('Original de facture illisible ou modifié : document %d, facture %d.', $original->getKey(), $modele->getKey())));

            return response()->json([
                'code' => 'document_fige_illisible',
                'message' => 'L\'original de cette facture est introuvable ou a été modifié : il ne peut pas être affiché. Prévenez l\'administrateur.',
            ], 500);
        }

        return response($fige, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $original->nom_fichier . '"',
            'Cache-Control' => 'private, no-store',
            'X-Document-Fige' => '1',
            'X-Document-Empreinte' => $original->empreinte,
        ]);
    }

    /**
     * GET /api/factures/{facture}/etat-reglements/pdf --- l'état des règlements.
     *
     * Refusé pour un brouillon, pour un avoir et pour une facture annulée.
     *
     * @param Request $request
     * @param int $facture
     * @return Response|JsonResponse
     *
     * @throws ValidationException
     */
    public function etat(Request $request, int $facture): Response|JsonResponse
    {
        abort_unless($request->user()->can('factures.voir'), 403);

        $modele = Facture::query()
            ->with(['chantier', 'devis', 'client.adresses', 'paiements', 'avoir'])
            ->findOrFail($facture);

        if ((string) $modele->statut === Facture::BROUILLON) {
            throw ValidationException::withMessages(['facture' => 'Un brouillon n\'a pas d\'état des règlements : validez d\'abord la facture.']);
        }
        if ((string) $modele->type === Facture::AVOIR) {
            throw ValidationException::withMessages(['facture' => 'Un avoir ne se règle pas : il n\'a pas d\'état des règlements.']);
        }
        if ((string) $modele->statut === Facture::ANNULEE) {
            throw ValidationException::withMessages(['facture' => sprintf('Cette facture est annulée par l\'avoir n° %s : elle n\'a pas d\'état des règlements.', (string) $modele->avoir?->numero)]);
        }

        $document = DocumentFacture::courant();

        return $this->rendre($document->pagesEtat($modele), $document->nomDeFichierEtat($modele));
    }

    /**
     * Fabrique un PDF qui n'est pas gardé, et le rend.
     *
     * @param array{corps: string, pied: string} $pages
     * @param string $nom
     * @return Response|JsonResponse
     */
    private function rendre(array $pages, string $nom): Response|JsonResponse
    {
        // Le moteur se remplace sans toucher au reste : il suffit de lier une autre classe à MoteurPdf.
        $moteur = app()->bound(MoteurPdf::class) ? app(MoteurPdf::class) : new MoteurGotenberg();

        try {
            $pdf = $moteur->rendre($pages['corps'], $pages['pied']);
        } catch (MoteurPdfIndisponible $erreur) {
            report($erreur);

            return $this->indisponible();
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $nom . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @return JsonResponse
     */
    private function indisponible(): JsonResponse
    {
        return response()->json([
            'code' => 'pdf_indisponible',
            'message' => 'Le PDF ne peut pas être produit pour le moment : le moteur de PDF ne répond pas. Réessayez dans quelques instants.',
        ], 503);
    }
}
