<?php

namespace App\Services\Planning;

use App\Models\Chantier;
use App\Models\Intervention;
use App\Models\Outil;
use App\Models\User;
use App\Services\Outillage\DroitsOutillage;
use App\Services\Outillage\FicheOutil;
use Illuminate\Support\Carbon;

/**
 * Ce que l'API dit du planning (tâche 3.11, lot PL1).
 *
 * Qui voit quoi :
 *  - ceux qui voient le planning et les chantiers (Direction, Conducteur de
 *    travaux, Commercial, Administratif) voient tout le planning ;
 *  - celui qui voit le planning sans voir les chantiers (le Salarié
 *    terrain) ne voit que ses propres interventions. Pour celles
 *    d'aujourd'hui ou à venir, il a l'adresse du chantier et les outils qui
 *    s'y trouvent, sans prix, en lecture seule.
 *
 * Les heures sont données à l'heure de Paris.
 */
final class FichePlanning
{
    /**
     * @param User|null $utilisateur
     * @return bool L'utilisateur voit-il tout le planning, ou seulement le sien ?
     */
    public static function voitTout(?User $utilisateur): bool
    {
        return $utilisateur !== null && $utilisateur->can('planning.voir') && $utilisateur->can('chantiers.voir');
    }

    /**
     * @param Carbon|null $instant
     * @return string|null L'instant, à l'heure de Paris (ISO 8601).
     */
    public static function heure(?Carbon $instant): ?string
    {
        return $instant?->copy()->setTimezone(GestionPlanning::FUSEAU)->toIso8601String();
    }

    /**
     * @param Intervention $intervention Avec ses relations `chantier.adresseChantier`, `utilisateur`, `createur`.
     * @param User $lecteur
     * @param bool|null $enConflit Connu de la liste ; sinon, recherché.
     * @param bool $liste Dans une liste, les outils ne sont donnés qu'à celui qui ne voit que le sien.
     * @param bool|null $absent Connu de la liste ; sinon, recherché (lot PL2).
     * @return array<string, mixed>
     */
    public static function intervention(Intervention $intervention, User $lecteur, ?bool $enConflit = null, bool $liste = false, ?bool $absent = null): array
    {
        $chantier = $intervention->chantier;
        $adresse = $chantier?->adresseChantier;
        $personne = $intervention->utilisateur;
        $statut = (string) $intervention->statut;
        $tout = self::voitTout($lecteur);
        // « Ses chantiers » : une intervention non annulée, d'aujourd'hui ou à venir.
        $actuelle = $statut !== Intervention::ANNULEE && $intervention->fin_le->greaterThanOrEqualTo(self::aujourdhui());

        $enConflit ??= $statut !== Intervention::ANNULEE && Intervention::query()
            ->where('utilisateur_id', $intervention->utilisateur_id)
            ->where('statut', '!=', Intervention::ANNULEE)
            ->whereKeyNot($intervention->getKey())
            ->where('debut_le', '<', $intervention->fin_le)
            ->where('fin_le', '>', $intervention->debut_le)
            ->exists();
        // Lot PL2 : la personne a-t-elle un congé validé sur ce créneau ?
        $absent ??= $statut !== Intervention::ANNULEE && $intervention->utilisateur_id !== null
            && GestionConges::absencesPendant((int) $intervention->utilisateur_id, $intervention->debut_le, $intervention->fin_le)->isNotEmpty();

        // Les outils du chantier : pour qui voit l'outillage, ou pour la personne affectée sur une intervention actuelle.
        $outils = null;
        if ($chantier !== null && ((! $liste && DroitsOutillage::voit($lecteur)) || (! $tout && $actuelle))) {
            $outils = array_map(
                fn (array $outil): array => array_intersect_key($outil, array_flip(['id', 'numero', 'designation', 'etat', 'etat_libelle'])),
                FicheOutil::duChantier($chantier)
            );
        }

        return [
            'id' => $intervention->getKey(),
            'statut' => $statut,
            'statut_libelle' => Intervention::STATUTS[$statut] ?? $statut,
            'debut_le' => self::heure($intervention->debut_le),
            'fin_le' => self::heure($intervention->fin_le),
            'utilisateur' => $personne === null ? null : ['id' => $personne->getKey(), 'name' => $personne->name],
            'chantier' => $chantier === null ? null : [
                'id' => $chantier->getKey(),
                'numero' => $chantier->numero,
                'titre' => $chantier->titre,
                'ville' => $adresse?->ville,
                // L'adresse complète : pour qui voit tout, et pour la personne affectée sur une intervention actuelle.
                'adresse' => $adresse !== null && ($tout || $actuelle)
                    ? ['ligne1' => $adresse->ligne1, 'code_postal' => $adresse->code_postal, 'ville' => $adresse->ville]
                    : null,
            ],
            'notes' => $intervention->notes,
            // La même personne est-elle planifiée ailleurs sur ce créneau, ou absente ?
            'en_conflit' => (bool) $enConflit || (bool) $absent,
            // Lot PL2 : la personne a un congé validé sur ce créneau.
            'absent' => (bool) $absent,
            'outils' => $outils,
            'annulee_motif' => $intervention->annulee_motif,
            'createur' => $tout ? $intervention->createur?->name : null,
            // Ce que le lecteur peut faire ensuite.
            'actions_possibles' => self::actions($intervention, $lecteur),
        ];
    }

    /**
     * Les interventions à venir d'un chantier, pour la fiche du chantier.
     *
     * @param Chantier $chantier
     * @return list<array<string, mixed>>
     */
    public static function duChantier(Chantier $chantier): array
    {
        return Intervention::query()
            ->with('utilisateur:id,name')
            ->where('chantier_id', $chantier->getKey())
            ->where('statut', '!=', Intervention::ANNULEE)
            ->where('fin_le', '>=', self::aujourdhui())
            ->orderBy('debut_le')
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->map(fn (Intervention $i): array => [
                'id' => $i->getKey(),
                'statut' => (string) $i->statut,
                'debut_le' => self::heure($i->debut_le),
                'fin_le' => self::heure($i->fin_le),
                'utilisateur' => $i->utilisateur === null ? null : ['id' => $i->utilisateur->getKey(), 'name' => $i->utilisateur->name],
            ])->all();
    }

    /**
     * @return Carbon Le début de la journée d'aujourd'hui à Paris, dans le fuseau de l'application.
     */
    public static function aujourdhui(): Carbon
    {
        return Carbon::now(GestionPlanning::FUSEAU)->startOfDay()->setTimezone((string) config('app.timezone'));
    }

    /**
     * @param Intervention $intervention
     * @param User $lecteur
     * @return list<string>
     */
    private static function actions(Intervention $intervention, User $lecteur): array
    {
        if ((string) $intervention->statut !== Intervention::PLANIFIEE) {
            return [];
        }
        $commencee = ! $intervention->debut_le->greaterThan(now());

        return array_values(array_filter([
            $lecteur->can('planning.modifier') ? 'modifier' : null,
            $lecteur->can('planning.modifier') ? 'annuler' : null,
            $lecteur->can('planning.modifier') && $commencee ? 'realiser' : null,
            $lecteur->can('planning.supprimer') && ! $commencee ? 'supprimer' : null,
        ]));
    }
}
