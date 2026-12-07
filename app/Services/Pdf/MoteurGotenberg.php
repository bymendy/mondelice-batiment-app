<?php

namespace App\Services\Pdf;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Moteur de PDF Gotenberg (lot P2, décision du 4 décembre 2026).
 *
 * Gotenberg est appelé directement, sans bibliothèque intermédiaire
 * (décision du 6 décembre 2026) : une seule requête HTTP, avec la page
 * `index.html` et, s'il y en a un, le pied de page `footer.html`.
 *
 * Format A4. Les marges sont posées ici, pour laisser sa place au pied de page.
 */
final class MoteurGotenberg implements MoteurPdf
{
    /**
     * Réglages de mise en page envoyés à Gotenberg (en pouces).
     *
     * @var array<string, string>
     */
    private const MISE_EN_PAGE = [
        'paperWidth' => '8.27',
        'paperHeight' => '11.7',
        'marginTop' => '0.5',
        'marginBottom' => '0.9',
        'marginLeft' => '0.5',
        'marginRight' => '0.5',
        'printBackground' => 'true',
    ];

    /**
     * {@inheritDoc}
     */
    public function rendre(string $html, ?string $pied = null): string
    {
        $url = rtrim((string) config('pdf.gotenberg.url', 'http://gotenberg:3000'), '/') . '/forms/chromium/convert/html';

        try {
            $requete = Http::timeout((int) config('pdf.gotenberg.delai', 30))
                ->attach('files', $html, 'index.html', ['Content-Type' => 'text/html']);
            if ($pied !== null) {
                $requete = $requete->attach('files', $pied, 'footer.html', ['Content-Type' => 'text/html']);
            }
            $reponse = $requete->post($url, self::MISE_EN_PAGE);
        } catch (Throwable $erreur) {
            throw new MoteurPdfIndisponible('Le moteur de PDF ne répond pas.', 0, $erreur);
        }

        $contenu = (string) $reponse->body();
        if (! $reponse->successful() || ! str_starts_with($contenu, '%PDF')) {
            throw new MoteurPdfIndisponible(sprintf('Le moteur de PDF a refusé la demande (code %d).', $reponse->status()));
        }

        return $contenu;
    }
}
