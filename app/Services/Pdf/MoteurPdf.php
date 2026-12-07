<?php

namespace App\Services\Pdf;

/**
 * Moteur de PDF : reçoit une page HTML, renvoie un PDF (lot P2).
 *
 * Le reste de l'application ne connaît que cette interface : changer de
 * moteur (Gotenberg aujourd'hui, WeasyPrint en solution de repli) ne touche
 * qu'une classe.
 */
interface MoteurPdf
{
    /**
     * @param string $html Page HTML complète (le corps du document).
     * @param string|null $pied Page HTML complète du pied de page, répétée sur chaque page.
     * @return string Le contenu du fichier PDF.
     *
     * @throws MoteurPdfIndisponible Si le moteur ne répond pas ou refuse la demande.
     */
    public function rendre(string $html, ?string $pied = null): string;
}
