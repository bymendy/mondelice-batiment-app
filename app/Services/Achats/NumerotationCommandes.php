<?php

namespace App\Services\Achats;

use App\Models\CommandeFournisseur;
use Illuminate\Support\Facades\DB;

/**
 * Numéro d'une commande fournisseur : « BC » (bon de commande) + année +
 * tiret + rang sur 4 chiffres (BC2026-0001), attribué dès la création. Même
 * forme que le numéro des devis (DE2026-0036) et des chantiers (CH2026-0001).
 *
 * La suite est propre à chaque entreprise et à chaque année. Un numéro n'est
 * jamais réutilisé : les commandes supprimées comptent dans le calcul. Un
 * verrou de transaction évite que deux créations simultanées prennent le
 * même numéro ; l'index unique de la base reste le dernier garde-fou.
 */
class NumerotationCommandes
{
    /**
     * Attribue et enregistre le numéro de la commande.
     *
     * @param CommandeFournisseur $commande Une commande déjà enregistrée (son entreprise est connue).
     * @return string Le numéro attribué.
     */
    public function attribuer(CommandeFournisseur $commande): string
    {
        return DB::transaction(function () use ($commande): string {
            $annee = ($commande->created_at ?? now())->format('Y');
            $prefixe = 'BC' . $annee . '-';

            DB::select('select pg_advisory_xact_lock(hashtext(?))', [$commande->tenant_id . '|commandes_fournisseur|' . $annee]);

            $dernier = CommandeFournisseur::withTrashed()
                ->where('numero', 'like', $prefixe . '%')
                ->max(DB::raw('CAST(substring(numero from \'-([0-9]+)$\') AS integer)'));

            $numero = $prefixe . str_pad((string) (((int) $dernier) + 1), 4, '0', STR_PAD_LEFT);

            $commande->forceFill(['numero' => $numero])->save();

            return $numero;
        });
    }
}
