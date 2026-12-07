<?php

namespace App\Support;

use App\Models\Entreprise;
use DateTimeInterface;
use IntlDateFormatter;
use NumberFormatter;

/**
 * Seul endroit qui écrit un montant, un nombre ou une date sur un document
 * (lot P2, précaution du 4 décembre 2026 pour l'international).
 *
 * La présentation suit la langue, le pays et la monnaie de l'entreprise :
 * « 1 234,56 € » et « 06/12/2026 » pour une entreprise française.
 */
final class FormatDocument
{
    private string $locale;

    /**
     * @param string $langue Code de langue (« fr »).
     * @param string $pays Code ISO du pays (« FR »).
     * @param string $monnaie Code ISO de la monnaie (« EUR »).
     */
    public function __construct(string $langue = 'fr', string $pays = 'FR', private string $monnaie = 'EUR')
    {
        $this->locale = $langue . '_' . $pays;
    }

    /**
     * @param Entreprise $entreprise
     * @return self
     */
    public static function pour(Entreprise $entreprise): self
    {
        return new self((string) ($entreprise->langue ?: 'fr'), (string) ($entreprise->pays ?: 'FR'), (string) ($entreprise->monnaie ?: 'EUR'));
    }

    /**
     * Montant dans la monnaie de l'entreprise : « 1 234,56 € ».
     *
     * @param float|int|string|null $valeur
     * @return string
     */
    public function montant(float|int|string|null $valeur): string
    {
        $format = new NumberFormatter($this->locale, NumberFormatter::CURRENCY);

        return (string) $format->formatCurrency((float) $valeur, $this->monnaie);
    }

    /**
     * Nombre : « 12,5 ». Les zéros inutiles ne sont pas écrits.
     *
     * @param float|int|string|null $valeur
     * @param int $decimales Nombre maximal de décimales.
     * @return string
     */
    public function nombre(float|int|string|null $valeur, int $decimales = 2): string
    {
        $format = new NumberFormatter($this->locale, NumberFormatter::DECIMAL);
        $format->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, 0);
        $format->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $decimales);

        return (string) $format->format((float) $valeur);
    }

    /**
     * Quantité : jusqu'à quatre décimales.
     *
     * @param float|int|string|null $valeur
     * @return string
     */
    public function quantite(float|int|string|null $valeur): string
    {
        return $this->nombre($valeur, 4);
    }

    /**
     * Pourcentage : « 5,5 % ».
     *
     * @param float|int|string|null $valeur Valeur en pour cent (5.5 pour 5,5 %).
     * @return string
     */
    public function pourcentage(float|int|string|null $valeur): string
    {
        $format = new NumberFormatter($this->locale, NumberFormatter::PERCENT);
        $format->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, 0);
        $format->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 2);

        return (string) $format->format(((float) $valeur) / 100);
    }

    /**
     * Date courte : « 06/12/2026 ». Vide si la date manque.
     *
     * @param DateTimeInterface|null $date
     * @return string
     */
    public function date(?DateTimeInterface $date): string
    {
        if ($date === null) {
            return '';
        }

        $format = new IntlDateFormatter($this->locale, IntlDateFormatter::SHORT, IntlDateFormatter::NONE, $date->getTimezone());
        // Année toujours écrite sur quatre chiffres.
        $format->setPattern((string) preg_replace('/y+/', 'y', (string) $format->getPattern()));

        return (string) $format->format($date);
    }
}
