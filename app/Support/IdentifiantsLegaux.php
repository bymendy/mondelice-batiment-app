<?php

namespace App\Support;

/**
 * Contrôles de forme des identifiants légaux (lot P1) : SIRET et numéro de
 * TVA français, IBAN. Ils vérifient la forme et la clé, pas l'existence
 * réelle de l'entreprise ou du compte.
 */
final class IdentifiantsLegaux
{
    /**
     * Retire les espaces, points et tirets, et passe en majuscules.
     *
     * @param string|null $valeur
     * @return string
     */
    public static function nettoyer(?string $valeur): string
    {
        return strtoupper((string) preg_replace('/[\s.\-]+/', '', (string) $valeur));
    }

    /**
     * SIRET : 14 chiffres et clé de Luhn. Cas particulier de La Poste
     * (SIREN 356000000) : la somme des chiffres est un multiple de 5.
     *
     * @param string $siret Déjà nettoyé.
     * @return bool
     */
    public static function siretValide(string $siret): bool
    {
        if (preg_match('/^\d{14}$/', $siret) !== 1) {
            return false;
        }

        if (str_starts_with($siret, '356000000')) {
            return array_sum(str_split($siret)) % 5 === 0;
        }

        $somme = 0;
        foreach (str_split(strrev($siret)) as $rang => $chiffre) {
            $valeur = (int) $chiffre;
            if ($rang % 2 === 1) {
                $valeur *= 2;
                if ($valeur > 9) {
                    $valeur -= 9;
                }
            }
            $somme += $valeur;
        }

        return $somme % 10 === 0;
    }

    /**
     * Numéro de TVA intracommunautaire français calculé depuis le SIREN
     * (les 9 premiers chiffres du SIRET).
     *
     * @param string $siret Déjà nettoyé et valide.
     * @return string Par exemple `FR44732829320`.
     */
    public static function tvaFrancaise(string $siret): string
    {
        $siren = substr($siret, 0, 9);
        $cle = (12 + 3 * ((int) $siren % 97)) % 97;

        return sprintf('FR%02d%s', $cle, $siren);
    }

    /**
     * IBAN : 15 à 34 caractères, clé de contrôle modulo 97.
     *
     * @param string $iban Déjà nettoyé.
     * @return bool
     */
    public static function ibanValide(string $iban): bool
    {
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban) !== 1) {
            return false;
        }

        $reste = 0;
        foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $caractere) {
            $valeur = ctype_digit($caractere) ? $caractere : (string) (ord($caractere) - 55);
            foreach (str_split($valeur) as $chiffre) {
                $reste = ($reste * 10 + (int) $chiffre) % 97;
            }
        }

        return $reste === 1;
    }
}
