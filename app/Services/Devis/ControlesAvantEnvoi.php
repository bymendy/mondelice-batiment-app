<?php

namespace App\Services\Devis;

use App\Enums\TypeClient;
use App\Models\Devis;
use App\Models\User;
use App\Services\Entreprise\Cgv;
use App\Services\Entreprise\ProfilEntreprise;

/**
 * Contrôles avant l'envoi d'un devis (lot P4, règles du 10 décembre 2026).
 *
 * Deux listes :
 *  - les points bloquants : l'envoi est refusé tant qu'ils ne sont pas corrigés ;
 *  - les avertissements : l'envoi reste possible, mais l'auteur doit confirmer.
 *
 * Bloquants : aucune ligne, profil de l'entreprise incomplet (assurance
 * décennale comprise), adresse du chantier manquante, validité dépassée
 * (correctif du 10 décembre 2026 : le lien du client serait refusé dès
 * l'envoi, et le devis expirerait la nuit suivante).
 *
 * Avertissements : assurance ou label expiré, zone de la décennale vide,
 * conditions générales non validées par un juriste, variable des conditions
 * générales sans valeur, quantité de déchets non renseignée, doublon probable,
 * marge proche du minimum.
 *
 * Cette classe ne fait que lire : elle n'écrit rien et ne journalise rien.
 * Les seuils de marge et de remise gardent leur propre contrôle
 * (ControleSeuilsDevis), fait au moment de l'envoi.
 */
class ControlesAvantEnvoi
{
    /** Avertissements du profil de l'entreprise repris ici. Les autres ne concernent pas un envoi. */
    private const DU_PROFIL = ['assurance_expiree', 'assurance_zone_absente', 'label_expire'];

    /**
     * @param Devis $devis
     * @param User|null $utilisateur Le doublon n'est cherché que parmi les devis qu'il peut voir.
     * @return array{bloquants: list<array<string, string>>, avertissements: list<array<string, string>>}
     */
    public function pour(Devis $devis, ?User $utilisateur): array
    {
        return [
            'bloquants' => $this->bloquants($devis),
            'avertissements' => $this->avertissements($devis, $utilisateur),
        ];
    }

    /**
     * @param Devis $devis
     * @return list<array<string, string>>
     */
    private function bloquants(Devis $devis): array
    {
        $bloquants = [];

        if (! $devis->lignes()->exists()) {
            $bloquants[] = ['code' => 'aucune_ligne', 'message' => 'Le devis n\'a aucune ligne.'];
        }

        foreach (ProfilEntreprise::manquants(ProfilEntreprise::entreprise(), ProfilEntreprise::assurances()) as $manquant) {
            $bloquants[] = [
                'code' => 'profil_incomplet',
                'champ' => $manquant['champ'],
                'message' => 'Profil de l\'entreprise incomplet : ' . $manquant['libelle'] . '.',
            ];
        }

        if ($devis->adresse_chantier_id === null) {
            $bloquants[] = ['code' => 'adresse_chantier_absente', 'message' => 'L\'adresse du chantier n\'est pas renseignée.'];
        }

        // La date de fin de validité est le dernier jour valable, dans le fuseau de l'entreprise.
        if ($devis->date_expiration !== null
            && $devis->date_expiration->toDateString() < AutomatisationsDevis::aujourdhui()->toDateString()) {
            $bloquants[] = [
                'code' => 'validite_depassee',
                'message' => sprintf(
                    'La validité du devis est dépassée depuis le %s. Changez la date du devis ou sa durée de validité.',
                    $devis->date_expiration->format('d/m/Y')
                ),
            ];
        }

        return $bloquants;
    }

    /**
     * @param Devis $devis
     * @param User|null $utilisateur
     * @return list<array<string, string>>
     */
    private function avertissements(Devis $devis, ?User $utilisateur): array
    {
        $entreprise = ProfilEntreprise::entreprise();
        $conditions = ProfilEntreprise::conditions();

        $avertissements = array_values(array_filter(
            ProfilEntreprise::avertissements($entreprise, ProfilEntreprise::assurances(), $conditions),
            fn (array $a): bool => in_array($a['code'], self::DU_PROFIL, true)
        ));

        // Conditions générales jointes au devis.
        $cgv = $devis->cgv_jointes === false ? null : Cgv::courante();
        if ($cgv !== null) {
            if ($cgv->valide_par === null) {
                $avertissements[] = [
                    'code' => 'cgv_non_validees',
                    'message' => sprintf('Les conditions générales (version %d) ne sont pas validées par un juriste.', $cgv->version),
                ];
            }

            $public = $devis->client !== null && $devis->client->type === TypeClient::Particulier ? 'particulier' : 'professionnel';
            $clauses = array_values(array_filter(
                $cgv->clauses ?? [],
                fn (array $clause): bool => in_array($clause['public'] ?? 'tous', ['tous', $public], true)
            ));
            $valeurs = Cgv::valeurs($entreprise, $conditions, $devis);
            $vides = array_values(array_filter(Cgv::variablesDe($clauses), fn (string $nom): bool => ($valeurs[$nom] ?? null) === null));
            if ($vides !== []) {
                $avertissements[] = [
                    'code' => 'cgv_variable_vide',
                    'message' => 'Conditions générales : valeur manquante, imprimée « à compléter » : '
                        . implode(' ; ', array_map(fn (string $nom): string => Cgv::VARIABLES[$nom] ?? $nom, $vides)) . '.',
                ];
            }
        }

        if ($devis->dechets_quantite === null) {
            $avertissements[] = [
                'code' => 'dechets_quantite_absente',
                'message' => 'La quantité estimée de déchets n\'est pas renseignée.',
            ];
        }

        $detail = (new CalculTotauxDevis())->calculer($devis->lignes()->get(), $devis->deductions()->get());

        $doublon = $utilisateur === null ? null : $this->doublon($devis, $utilisateur, round((float) $detail['total_ht'], 2));
        if ($doublon !== null) {
            $avertissements[] = [
                'code' => 'doublon_probable',
                'message' => sprintf('Doublon probable : le devis %s a le même client, le même chantier et le même montant.', $doublon),
            ];
        }

        if (app(ControleSeuilsDevis::class)->indicateur($detail['marge'])['couleur'] === 'orange') {
            $avertissements[] = ['code' => 'marge_proche_du_seuil', 'message' => 'La marge du devis est proche du minimum.'];
        }

        return $avertissements;
    }

    /**
     * Un autre devis encore en cours ou accepté, pour le même client, le même
     * chantier et le même montant hors taxes. Les versions et les avenants du
     * même devis ne sont pas des doublons.
     *
     * @param Devis $devis
     * @param User $utilisateur
     * @param float $totalHt
     * @return string|null Le numéro du devis trouvé.
     */
    private function doublon(Devis $devis, User $utilisateur, float $totalHt): ?string
    {
        if ($totalHt <= 0 || $devis->adresse_chantier_id === null) {
            return null;
        }

        $racine = $devis->version_origine_id ?? $devis->getKey();
        $famille = array_values(array_filter([$devis->getKey(), $racine, $devis->devis_parent_id]));

        $autre = AccesDevis::visibles($utilisateur)
            ->where('client_id', $devis->client_id)
            ->where('adresse_chantier_id', $devis->adresse_chantier_id)
            ->where('total_ht', number_format($totalHt, 2, '.', ''))
            ->whereIn('statut', array_merge(StatutsDevis::BROUILLON, StatutsDevis::ENVOYE, ['accepte']))
            ->whereNotIn('id', $famille)
            ->where(fn ($q) => $q->whereNull('version_origine_id')->orWhere('version_origine_id', '!=', $racine))
            ->where(fn ($q) => $q->whereNull('devis_parent_id')->orWhereNotIn('devis_parent_id', $famille))
            ->orderBy('id')
            ->first();

        return $autre === null ? null : (string) ($autre->numero ?: '#' . $autre->getKey());
    }
}
