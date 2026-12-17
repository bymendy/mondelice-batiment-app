<?php

namespace App\Services\Outillage;

use App\Models\Outil;
use Illuminate\Support\Facades\DB;

/**
 * Numéro interne d'un outil : « OU- » + rang sur 4 chiffres (OU-0001),
 * attribué à la création. C'est le numéro à graver ou à coller sur l'outil.
 *
 * La suite est propre à chaque entreprise, sans remise à zéro par année : un
 * outil garde son numéro toute sa vie. Un numéro n'est jamais réutilisé : les
 * fiches supprimées comptent. Un verrou de transaction évite que deux
 * créations simultanées prennent le même numéro ; l'index unique de la base
 * reste le dernier garde-fou.
 */
class NumerotationOutils
{
    /**
     * Attribue et enregistre le numéro de l'outil.
     *
     * @param Outil $outil Un outil déjà enregistré (son entreprise est connue).
     * @return string Le numéro attribué.
     */
    public function attribuer(Outil $outil): string
    {
        return DB::transaction(function () use ($outil): string {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', [$outil->tenant_id . '|outils']);

            $dernier = Outil::withTrashed()
                ->where('numero', 'like', 'OU-%')
                ->max(DB::raw('CAST(substring(numero from \'-([0-9]+)$\') AS integer)'));

            $numero = 'OU-' . str_pad((string) (((int) $dernier) + 1), 4, '0', STR_PAD_LEFT);

            $outil->forceFill(['numero' => $numero])->save();

            return $numero;
        });
    }
}
