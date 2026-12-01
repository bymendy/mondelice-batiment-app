<?php

namespace App\Services\Devis;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Liste des devis : une ligne par devis, quel que soit son nombre de versions
 * (lot V2, décisions du 27 novembre 2026).
 *
 * La version montrée est celle qui compte pour le dossier : la version
 * acceptée s'il y en a une, sinon la plus récente encore ouverte, sinon la
 * plus récente. Seules les versions que l'utilisateur a le droit de voir
 * entrent dans ce choix et dans le compte.
 */
final class ListeVersionsDevis
{
    /**
     * Condition « même groupe de versions que la ligne de la liste ».
     */
    private const MEME_GROUPE = 'v.tenant_id = devis.tenant_id and v.deleted_at is null'
        . ' and coalesce(v.version_origine_id, v.id) = coalesce(devis.version_origine_id, devis.id)';

    /**
     * Ajoute à chaque ligne de la liste la colonne `nombre_versions`.
     *
     * @param Builder $requete Requête sur les devis.
     * @param User $utilisateur
     * @return void
     */
    public static function compter(Builder $requete, User $utilisateur): void
    {
        [$visible, $liaisons] = self::visible($utilisateur);

        $requete->select('devis.*')->selectRaw(
            '(select count(*) from devis as v where ' . self::MEME_GROUPE . $visible . ') as nombre_versions',
            $liaisons
        );
    }

    /**
     * Ne garde qu'une version par devis : celle qui compte pour le dossier.
     *
     * @param Builder $requete Requête sur les devis.
     * @param User $utilisateur
     * @return void
     */
    public static function uneParDevis(Builder $requete, User $utilisateur): void
    {
        [$visible, $liaisons] = self::visible($utilisateur);
        $ouverts = array_merge(StatutsDevis::BROUILLON, StatutsDevis::ENVOYE);
        $marques = implode(', ', array_fill(0, count($ouverts), '?'));

        $requete->whereRaw(
            'devis.id = (select v.id from devis as v where ' . self::MEME_GROUPE . $visible
            . " order by (case when v.statut = 'accepte' then 0 when v.statut in ({$marques}) then 1 else 2 end),"
            . ' coalesce(v.rang_version, 1) desc, v.id desc limit 1)',
            array_merge($liaisons, $ouverts)
        );
    }

    /**
     * Le terme cherché est-il dans le numéro d'une autre version du même devis ?
     *
     * @param Builder $requete Sous-requête de recherche (les conditions sont liées par « ou »).
     * @param string $terme
     * @return void
     */
    public static function ouNumeroDUneVersion(Builder $requete, string $terme): void
    {
        $requete->orWhereRaw(
            'exists (select 1 from devis as v where ' . self::MEME_GROUPE . ' and v.numero ilike ?)',
            ['%' . $terme . '%']
        );
    }

    /**
     * Même règle que AccesDevis::visibles(), pour l'alias `v`.
     *
     * @param User $utilisateur
     * @return array{0: string, 1: list<int>}
     */
    private static function visible(User $utilisateur): array
    {
        if ($utilisateur->can('devis.voir_prives_autres')) {
            return ['', []];
        }

        return [" and (v.portee = 'entreprise' or v.auteur_id = ?)", [(int) $utilisateur->getKey()]];
    }
}
