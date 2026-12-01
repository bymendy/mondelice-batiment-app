<?php

namespace App\Services\Devis;

use App\Models\DeductionDevis;
use App\Models\Devis;
use App\Models\LigneDevis;
use App\Models\LotDevis;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Comparatif entre deux versions d'un même devis (lot V2, décisions du
 * 27 novembre 2026) : lignes ajoutées, retirées, modifiées ; remises ;
 * écart des totaux. Le sens est « de » (version de départ) « vers »
 * (version comparée) : une ligne ajoutée est dans « vers » et pas dans « de ».
 *
 * Deux lignes sont « la même ligne » quand elles descendent de la même ligne
 * d'origine (`lignes_devis.ligne_origine_id`, posé à la création d'une
 * version), même à plusieurs versions d'écart. Les remises n'ont pas ce
 * lien : elles se rapprochent par libellé, type et lot.
 *
 * Ce service ne modifie rien.
 */
class ComparaisonDevis
{
    /**
     * Champs d'une ligne dont le changement est signalé.
     *
     * @var list<string>
     */
    private const CHAMPS = ['libelle', 'descriptif', 'lot', 'quantite', 'unite', 'prix_unitaire_ht', 'remise_pct', 'taux_tva', 'niveau_prestation'];

    /**
     * @var list<string>
     */
    private const NOMBRES = ['quantite', 'prix_unitaire_ht', 'remise_pct', 'taux_tva'];

    /**
     * @param Devis $de Version de départ.
     * @param Devis $vers Version comparée.
     * @param User|null $utilisateur
     * @return array<string, mixed>
     */
    public function comparer(Devis $de, Devis $vers, ?User $utilisateur): array
    {
        $origines = $this->origines($de);
        $lignesDe = $this->lignes($de, $origines);
        $lignesVers = $this->lignes($vers, $origines);

        $ajoutees = [];
        $modifiees = [];
        $inchangees = 0;
        foreach ($lignesVers as $racine => $apres) {
            $avant = $lignesDe[$racine] ?? null;
            if ($avant === null) {
                $ajoutees[] = $apres;

                continue;
            }
            $champs = $this->champsModifies($avant, $apres);
            if ($champs === []) {
                $inchangees++;

                continue;
            }
            $modifiees[] = [
                'avant' => $avant,
                'apres' => $apres,
                'champs' => $champs,
                'ecart_montant_ht' => round($apres['montant_ht'] - $avant['montant_ht'], 2),
            ];
        }
        $retirees = array_values(array_diff_key($lignesDe, $lignesVers));

        $remises = $this->remises($de, $vers);
        $totauxDe = $this->totaux($de, $utilisateur);
        $totauxVers = $this->totaux($vers, $utilisateur);
        $ecartHt = round($totauxVers['total_ht'] - $totauxDe['total_ht'], 2);

        return [
            'de' => $totauxDe,
            'vers' => $totauxVers,
            'ecart' => [
                'total_ht' => $ecartHt,
                'total_tva' => round($totauxVers['total_tva'] - $totauxDe['total_tva'], 2),
                'total_ttc' => round($totauxVers['total_ttc'] - $totauxDe['total_ttc'], 2),
                'pourcentage_ht' => abs($totauxDe['total_ht']) < 0.005 ? null : round($ecartHt / $totauxDe['total_ht'] * 100, 2),
            ],
            'lignes' => [
                'ajoutees' => $ajoutees,
                'retirees' => $retirees,
                'modifiees' => $modifiees,
                'inchangees' => $inchangees,
            ],
            'remises' => $remises,
            'resume' => $this->resume(count($ajoutees), count($retirees), count($modifiees), $remises, $ecartHt),
        ];
    }

    /**
     * Pour chaque ligne de toutes les versions du groupe : la ligne dont elle est la copie.
     *
     * @param Devis $devis
     * @return array<int, int|null>
     */
    private function origines(Devis $devis): array
    {
        $racine = VersionsDevis::racine($devis);
        $devisIds = Devis::withTrashed()
            ->where(fn ($q) => $q->whereKey($racine)->orWhere('version_origine_id', $racine))
            ->pluck('id');

        return LigneDevis::query()
            ->whereIn('devis_id', $devisIds)
            ->pluck('ligne_origine_id', 'id')
            ->map(fn ($origine): ?int => $origine === null ? null : (int) $origine)
            ->all();
    }

    /**
     * Lignes d'un devis, indexées par leur ligne d'origine la plus ancienne.
     *
     * @param Devis $devis
     * @param array<int, int|null> $origines
     * @return array<int, array<string, mixed>>
     */
    private function lignes(Devis $devis, array $origines): array
    {
        $lots = LotDevis::query()->where('devis_id', $devis->getKey())->pluck('libelle', 'id');
        $lignes = [];

        foreach (LigneDevis::query()->where('devis_id', $devis->getKey())->orderBy('ordre')->orderBy('id')->get() as $ligne) {
            $racine = (int) $ligne->getKey();
            // On remonte de copie en copie ; le compteur protège d'une boucle.
            for ($tour = 0; $tour < 1000 && ($origines[$racine] ?? null) !== null && array_key_exists($origines[$racine], $origines); $tour++) {
                $racine = $origines[$racine];
            }

            $quantite = (float) $ligne->quantite;
            $prix = (float) $ligne->prix_unitaire_ht;
            $remise = (float) ($ligne->remise_pct ?? 0);

            $lignes[$racine] = [
                'id' => (int) $ligne->getKey(),
                'libelle' => (string) $ligne->libelle,
                'descriptif' => $ligne->descriptif,
                'lot' => $ligne->lot_id === null ? null : ($lots[$ligne->lot_id] ?? null),
                'quantite' => $quantite,
                'unite' => $ligne->unite,
                'prix_unitaire_ht' => $prix,
                'remise_pct' => $remise,
                'taux_tva' => (float) $ligne->taux_tva,
                'niveau_prestation' => $ligne->niveau_prestation,
                'montant_ht' => round($quantite * $prix * (1 - $remise / 100), 2),
            ];
        }

        return $lignes;
    }

    /**
     * @param array<string, mixed> $avant
     * @param array<string, mixed> $apres
     * @return list<string>
     */
    private function champsModifies(array $avant, array $apres): array
    {
        $champs = [];
        foreach (self::CHAMPS as $champ) {
            $different = in_array($champ, self::NOMBRES, true)
                ? abs((float) $avant[$champ] - (float) $apres[$champ]) > 0.00005
                : (string) ($avant[$champ] ?? '') !== (string) ($apres[$champ] ?? '');
            if ($different) {
                $champs[] = $champ;
            }
        }

        return $champs;
    }

    /**
     * @param Devis $de
     * @param Devis $vers
     * @return array{ajoutees: list<array<string, mixed>>, retirees: list<array<string, mixed>>, modifiees: list<array<string, mixed>>, inchangees: int}
     */
    private function remises(Devis $de, Devis $vers): array
    {
        $avant = $this->remisesDe($de);
        $resultat = ['ajoutees' => [], 'retirees' => [], 'modifiees' => [], 'inchangees' => 0];

        foreach ($this->remisesDe($vers) as $cle => $liste) {
            foreach ($liste as $apres) {
                $ancienne = isset($avant[$cle]) ? array_shift($avant[$cle]) : null;
                if ($ancienne === null) {
                    $resultat['ajoutees'][] = $apres;
                } elseif (abs($ancienne['valeur'] - $apres['valeur']) > 0.005) {
                    $resultat['modifiees'][] = ['avant' => $ancienne, 'apres' => $apres];
                } else {
                    $resultat['inchangees']++;
                }
            }
        }
        foreach ($avant as $liste) {
            foreach ($liste as $restante) {
                $resultat['retirees'][] = $restante;
            }
        }

        return $resultat;
    }

    /**
     * Remises d'un devis, regroupées par libellé, type et lot.
     *
     * @param Devis $devis
     * @return array<string, list<array<string, mixed>>>
     */
    private function remisesDe(Devis $devis): array
    {
        $lots = LotDevis::query()->where('devis_id', $devis->getKey())->pluck('libelle', 'id');
        $groupes = [];

        foreach (DeductionDevis::query()->where('devis_id', $devis->getKey())->orderBy('ordre')->orderBy('id')->get() as $remise) {
            $lot = $remise->lot_id === null ? null : ($lots[$remise->lot_id] ?? null);
            $groupes[mb_strtolower((string) $remise->libelle) . '|' . $remise->type . '|' . ($lot ?? '')][] = [
                'id' => (int) $remise->getKey(),
                'libelle' => (string) $remise->libelle,
                'type' => (string) $remise->type,
                'valeur' => (float) $remise->valeur,
                'lot' => $lot,
            ];
        }

        return $groupes;
    }

    /**
     * @param Devis $devis
     * @param User|null $utilisateur
     * @return array<string, mixed>
     */
    private function totaux(Devis $devis, ?User $utilisateur): array
    {
        $calcul = (new CalculTotauxDevis())->calculer($devis->lignes()->get(), $devis->deductions()->get());

        $totaux = [
            'id' => (int) $devis->getKey(),
            'numero' => $devis->numero,
            'rang' => (int) ($devis->rang_version ?? 1),
            'titre' => $devis->titre,
            'statut' => (string) $devis->statut,
            'statut_libelle' => StatutsDevis::libelle((string) $devis->statut),
            'total_ht' => (float) $calcul['total_ht'],
            'total_tva' => (float) $calcul['total_tva'],
            'total_ttc' => (float) $calcul['total_ttc'],
        ];
        // La marge ne sort que pour ceux qui ont le droit de la voir.
        if (PresentationDevis::voitMarge($utilisateur) && isset($calcul['marge'])) {
            $totaux['marge'] = $calcul['marge'];
        }

        return $totaux;
    }

    /**
     * Phrase courte, lisible telle quelle à l'écran.
     *
     * @param int $ajoutees
     * @param int $retirees
     * @param int $modifiees
     * @param array<string, mixed> $remises
     * @param float $ecartHt
     * @return string
     */
    private function resume(int $ajoutees, int $retirees, int $modifiees, array $remises, float $ecartHt): string
    {
        $parties = [];
        if ($ajoutees > 0) {
            $parties[] = $ajoutees === 1 ? '1 ligne ajoutée' : "{$ajoutees} lignes ajoutées";
        }
        if ($retirees > 0) {
            $parties[] = $retirees === 1 ? '1 ligne retirée' : "{$retirees} lignes retirées";
        }
        if ($modifiees > 0) {
            $parties[] = $modifiees === 1 ? '1 ligne modifiée' : "{$modifiees} lignes modifiées";
        }
        $remisesChangees = count($remises['ajoutees']) + count($remises['retirees']) + count($remises['modifiees']);
        if ($remisesChangees > 0) {
            $parties[] = $remisesChangees === 1 ? '1 remise changée' : "{$remisesChangees} remises changées";
        }

        $texte = $parties === [] ? 'Aucune différence dans les lignes ni dans les remises' : implode(', ', $parties);
        $montant = number_format(abs($ecartHt), 2, ',', ' ') . ' €';

        return $texte . ' ; ' . (abs($ecartHt) < 0.005
            ? 'total HT identique.'
            : 'total HT ' . ($ecartHt > 0 ? '+' : '−') . $montant . '.');
    }
}
