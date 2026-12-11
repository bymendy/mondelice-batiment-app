<?php

namespace App\Services\Chantiers;

use App\Models\Chantier;
use Illuminate\Support\Facades\DB;

/**
 * Numéro d'un chantier : « CH » + année + tiret + rang sur 4 chiffres
 * (CH2026-0001), attribué dès la création. Même forme que le numéro des
 * devis (DE2026-0036).
 *
 * La suite est propre à chaque entreprise et à chaque année. Un numéro n'est
 * jamais réutilisé : les chantiers supprimés comptent dans le calcul. Un
 * verrou de transaction évite que deux créations simultanées prennent le
 * même numéro ; l'index unique de la base reste le dernier garde-fou.
 */
class NumerotationChantiers
{
    /**
     * Attribue et enregistre le numéro du chantier.
     *
     * @param Chantier $chantier Un chantier déjà enregistré (son entreprise est connue).
     * @return string Le numéro attribué.
     */
    public function attribuer(Chantier $chantier): string
    {
        return DB::transaction(function () use ($chantier): string {
            $annee = ($chantier->created_at ?? now())->format('Y');
            $prefixe = 'CH' . $annee . '-';

            DB::select('select pg_advisory_xact_lock(hashtext(?))', [$chantier->tenant_id . '|chantiers|' . $annee]);

            $dernier = Chantier::withTrashed()
                ->where('numero', 'like', $prefixe . '%')
                ->max(DB::raw('CAST(substring(numero from \'-([0-9]+)$\') AS integer)'));

            $numero = $prefixe . str_pad((string) (((int) $dernier) + 1), 4, '0', STR_PAD_LEFT);

            $chantier->forceFill(['numero' => $numero])->save();

            return $numero;
        });
    }
}
