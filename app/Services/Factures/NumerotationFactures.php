<?php

namespace App\Services\Factures;

use App\Models\Facture;
use Illuminate\Support\Facades\DB;

/**
 * Numéro d'une facture : « FA » + année + tiret + rang sur 4 chiffres
 * (FA2026-0001) ; « AV » pour un avoir (AV2026-0001).
 *
 * Le numéro est donné à la validation, jamais avant : un brouillon supprimé
 * ne fait donc pas de trou. Chaque suite (factures, avoirs) est propre à
 * l'entreprise et à l'année, et elle est continue. Un verrou de transaction
 * évite que deux validations simultanées prennent le même numéro ; l'index
 * unique de la base reste le dernier garde-fou.
 */
class NumerotationFactures
{
    /**
     * @param string $type Le type de la facture.
     * @return string FA ou AV.
     */
    public static function prefixe(string $type): string
    {
        return $type === Facture::AVOIR ? 'AV' : 'FA';
    }

    /**
     * Prend le verrou de la suite : à appeler dans une transaction, avant de
     * lire la dernière date et de demander le numéro suivant.
     *
     * @param string $tenant
     * @param string $type
     * @return void
     */
    public function verrouiller(string $tenant, string $type): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', [$tenant . '|factures|' . self::prefixe($type)]);
    }

    /**
     * @param string $type
     * @param string $annee
     * @return string Le numéro suivant de la suite, pour l'entreprise courante.
     */
    public function suivant(string $type, string $annee): string
    {
        $prefixe = self::prefixe($type) . $annee . '-';
        $dernier = Facture::query()
            ->where('numero', 'like', $prefixe . '%')
            ->max(DB::raw('CAST(substring(numero from \'-([0-9]+)$\') AS integer)'));

        return $prefixe . str_pad((string) (((int) $dernier) + 1), 4, '0', STR_PAD_LEFT);
    }
}
