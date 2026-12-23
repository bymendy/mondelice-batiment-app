<?php

namespace App\Services\Entreprise;

use App\Models\Assurance;
use App\Models\ConditionsReglement;
use App\Models\Entreprise;
use App\Models\Parametre;
use App\Models\User;
use App\Support\IdentifiantsLegaux;
use Illuminate\Support\Collection;

/**
 * Profil de l'entreprise courante (lot P1, décisions du 4 décembre 2026) :
 * lecture, état « complet ou non », avertissements.
 *
 * Le profil est vide tant que rien n'est saisi : l'application dit ce qui
 * manque pour produire un devis. Dans ce lot, un profil incomplet n'empêche
 * rien ; le blocage de l'envoi viendra avec le PDF figé (lot P4).
 */
final class ProfilEntreprise
{
    /**
     * Minimum à renseigner pour un devis : champ => libellé.
     *
     * @var array<string, string>
     */
    public const OBLIGATOIRES = [
        'raison_sociale' => 'Raison sociale',
        'adresse' => 'Adresse',
        'code_postal' => 'Code postal',
        'ville' => 'Ville',
        'telephone' => 'Téléphone',
        'identifiant' => 'Identifiant de l\'entreprise (SIRET en France)',
    ];

    /**
     * Plafonds du délai de paiement entre professionnels, en jours, signalés
     * par un avertissement (règle française, à faire confirmer).
     *
     * @var array<string, int>
     */
    public const PLAFONDS_DELAI = ['net' => 60, 'fin_de_mois' => 45];

    /**
     * @return Entreprise Le profil enregistré, ou un profil vide non enregistré.
     */
    public static function entreprise(): Entreprise
    {
        return Entreprise::query()->first() ?? new Entreprise();
    }

    /**
     * @return ConditionsReglement Les conditions enregistrées, ou des conditions vides non enregistrées.
     */
    public static function conditions(): ConditionsReglement
    {
        return ConditionsReglement::query()->first() ?? new ConditionsReglement();
    }

    /**
     * @return Collection<int, Assurance>
     */
    public static function assurances(): Collection
    {
        return Assurance::query()->orderBy('type')->orderBy('id')->get();
    }

    /**
     * Ce qui manque pour produire un devis.
     *
     * @param Entreprise $entreprise
     * @param Collection<int, Assurance> $assurances
     * @return list<array{champ: string, libelle: string}>
     */
    public static function manquants(Entreprise $entreprise, Collection $assurances): array
    {
        $manquants = [];
        foreach (self::OBLIGATOIRES as $champ => $libelle) {
            if (trim((string) $entreprise->getAttribute($champ)) === '') {
                $manquants[] = ['champ' => $champ, 'libelle' => $libelle];
            }
        }

        if (! $assurances->contains(fn (Assurance $a): bool => $a->type === Assurance::DECENNALE)) {
            $manquants[] = ['champ' => 'assurance_decennale', 'libelle' => 'Assurance décennale (assureur et numéro de contrat)'];
        }

        return $manquants;
    }

    /**
     * Points à vérifier, qui n'empêchent rien.
     *
     * @param Entreprise $entreprise
     * @param Collection<int, Assurance> $assurances
     * @param ConditionsReglement $conditions
     * @return list<array{code: string, message: string}>
     */
    public static function avertissements(Entreprise $entreprise, Collection $assurances, ConditionsReglement $conditions): array
    {
        $avertissements = [];

        foreach ($assurances as $assurance) {
            if ($assurance->expiree()) {
                $avertissements[] = [
                    'code' => 'assurance_expiree',
                    'message' => sprintf('L\'assurance %s (%s) a expiré le %s.', self::libelleAssurance($assurance->type), $assurance->assureur, $assurance->date_fin->format('d/m/Y')),
                ];
            } elseif ($assurance->type === Assurance::DECENNALE && trim((string) $assurance->zone) === '') {
                $avertissements[] = [
                    'code' => 'assurance_zone_absente',
                    'message' => 'La zone couverte par l\'assurance décennale n\'est pas renseignée.',
                ];
            }
        }

        // Lot P3a : un label expiré n'est plus imprimé sur les devis.
        foreach (\App\Models\Label::query()->orderBy('id')->get() as $label) {
            if ($label->expire()) {
                $avertissements[] = [
                    'code' => 'label_expire',
                    'message' => sprintf('Le label %s a expiré le %s : il n\'est plus imprimé sur les devis.', $label->nom, $label->date_fin->format('d/m/Y')),
                ];
            }
        }

        $plafond = self::PLAFONDS_DELAI[$conditions->type_delai] ?? null;
        if ($entreprise->pays === 'FR' && $plafond !== null && $conditions->delai_jours !== null && $conditions->delai_jours > $plafond) {
            $avertissements[] = [
                'code' => 'delai_paiement_long',
                'message' => sprintf('Le délai de paiement de %d jours dépasse le plafond habituel entre professionnels (%d jours). À faire vérifier.', $conditions->delai_jours, $plafond),
            ];
        }

        if ($entreprise->regime_tva === 'franchise' && (float) Parametre::lire('tva_defaut') > 0) {
            $avertissements[] = [
                'code' => 'franchise_tva',
                'message' => 'L\'entreprise est en franchise de TVA, mais le taux de TVA par défaut des devis n\'est pas à 0 %.',
            ];
        }

        return $avertissements;
    }

    /**
     * Réponse complète de l'API : profil, assurances, conditions, état.
     *
     * @param User $utilisateur L'IBAN n'est donné en entier qu'avec `parametres.gerer`.
     * @return array<string, mixed>
     */
    public static function fiche(User $utilisateur): array
    {
        $entreprise = self::entreprise();
        $assurances = self::assurances();
        $conditions = self::conditions();
        $gere = $utilisateur->can('parametres.gerer');
        $manquants = self::manquants($entreprise, $assurances);

        $champs = [];
        foreach (Entreprise::CHAMPS as $champ) {
            $champs[$champ] = $entreprise->getAttribute($champ);
        }
        $champs['capital'] = $entreprise->capital !== null ? (float) $entreprise->capital : null;

        $siret = IdentifiantsLegaux::nettoyer($entreprise->identifiant);

        return array_merge($champs, [
            'tva_intracom_calculee' => $entreprise->pays === 'FR' && IdentifiantsLegaux::siretValide($siret)
                ? IdentifiantsLegaux::tvaFrancaise($siret)
                : null,
            'assurances' => $assurances->map(fn (Assurance $a): array => self::assurance($a))->values()->all(),
            'conditions_reglement' => self::conditionsPour($conditions, $gere),
            'complet' => $manquants === [],
            'manquants' => $manquants,
            'avertissements' => self::avertissements($entreprise, $assurances, $conditions),
            'modifiable' => $gere,
        ]);
    }

    /**
     * @param Assurance $assurance
     * @return array<string, mixed>
     */
    public static function assurance(Assurance $assurance): array
    {
        return [
            'id' => $assurance->getKey(),
            'type' => $assurance->type,
            'type_libelle' => self::libelleAssurance($assurance->type),
            'assureur' => $assurance->assureur,
            'numero_contrat' => $assurance->numero_contrat,
            'activites' => $assurance->activites,
            'zone' => $assurance->zone,
            'date_fin' => $assurance->date_fin?->toDateString(),
            'expiree' => $assurance->expiree(),
        ];
    }

    /**
     * @param ConditionsReglement $conditions
     * @param bool $gere Vrai si l'utilisateur a `parametres.gerer`.
     * @return array<string, mixed>
     */
    public static function conditionsPour(ConditionsReglement $conditions, bool $gere): array
    {
        return [
            'modes' => $conditions->modes ?? [],
            'iban' => $gere ? $conditions->iban : null,
            'iban_masque' => ConditionsReglement::masquer($conditions->iban),
            'bic' => $conditions->bic,
            'ordre_cheque' => $conditions->ordre_cheque,
            'delai_jours' => $conditions->delai_jours,
            'type_delai' => $conditions->type_delai,
            'taux_penalites' => $conditions->taux_penalites !== null ? (float) $conditions->taux_penalites : null,
            'indemnite_recouvrement' => $conditions->indemnite_recouvrement !== null ? (float) $conditions->indemnite_recouvrement : null,
            'mention_escompte' => $conditions->mention_escompte,
            'acompte_pct' => $conditions->acompte_pct !== null ? (float) $conditions->acompte_pct : null,
            'retenue_garantie_pct' => $conditions->retenue_garantie_pct !== null ? (float) $conditions->retenue_garantie_pct : null,
            'retenue_garantie_base' => $conditions->retenue_garantie_base ?: 'ttc',
            'indice_revision' => $conditions->indice_revision,
            'delai_paiement_acompte' => $conditions->delai_paiement_acompte,
            'majoration_impaye_pct' => $conditions->majoration_impaye_pct !== null ? (float) $conditions->majoration_impaye_pct : null,
            'indemnite_annulation_pct' => $conditions->indemnite_annulation_pct !== null ? (float) $conditions->indemnite_annulation_pct : null,
            'tribunal_competent' => $conditions->tribunal_competent,
            'tarif_regie' => $conditions->tarif_regie,
        ];
    }

    /**
     * @param string $type
     * @return string
     */
    public static function libelleAssurance(string $type): string
    {
        return $type === Assurance::DECENNALE ? 'décennale' : 'responsabilité civile';
    }
}
