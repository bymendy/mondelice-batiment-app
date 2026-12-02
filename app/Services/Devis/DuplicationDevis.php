<?php

namespace App\Services\Devis;

use App\Models\Devis;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * « Dupliquer » un devis (lot V2, décisions du 27 novembre 2026).
 *
 * La copie est un devis indépendant : nouveau numéro, nouvelle affaire, en
 * préparation, privé par défaut, au nom de celui qui duplique. Elle reprend
 * le contenu du devis copié (lots, lignes et sous-détails, remises,
 * paramètres et taux horaires), aux mêmes prix, mais ni son statut, ni ses
 * dérogations, ni son journal. Elle n'est pas une version : les deux devis
 * ne sont plus liés.
 *
 * Les notes du devis ne sont recopiées que si le client reste le même
 * (décision du 2 décembre 2026) : pour un autre client, elles sont laissées
 * vides, car elles peuvent contenir des informations sur le premier client.
 * Pour la même raison, le contrôleur exige alors un nouveau titre.
 *
 * Alerte de doublon : si un devis encore ouvert a le même client, le même
 * chantier et le même montant, la copie attend une confirmation.
 */
class DuplicationDevis
{
    /**
     * @param NumerotationDevis $numerotation
     * @param SynchronisationAffaireDevis $affaires
     * @param VersionsDevis $versions
     */
    public function __construct(
        private readonly NumerotationDevis $numerotation,
        private readonly SynchronisationAffaireDevis $affaires,
        private readonly VersionsDevis $versions,
    ) {
    }

    /**
     * Devis ouverts, visibles de l'utilisateur, qui auraient le même client,
     * le même chantier et le même montant que la copie.
     *
     * @param Devis $source
     * @param User $utilisateur
     * @param int $clientId Client de la copie.
     * @param int|null $adresseId Adresse de chantier de la copie.
     * @return Collection<int, Devis>
     */
    public function doublons(Devis $source, User $utilisateur, int $clientId, ?int $adresseId): Collection
    {
        // Un devis vide n'a pas de montant à comparer.
        if (abs((float) $source->total_ht) < 0.005) {
            return collect();
        }

        $requete = AccesDevis::visibles($utilisateur)
            ->whereNull('devis_parent_id')
            ->where('client_id', $clientId)
            ->where('total_ht', $source->total_ht)
            ->whereIn('statut', array_merge(StatutsDevis::BROUILLON, StatutsDevis::ENVOYE));

        $adresseId === null
            ? $requete->whereNull('adresse_chantier_id')
            : $requete->where('adresse_chantier_id', $adresseId);

        return $requete->orderBy('id')->get();
    }

    /**
     * @param Devis $source Devis copié.
     * @param User $auteur
     * @param array{client_id: int, adresse_chantier_id: int|null, titre?: string|null, portee?: string|null} $donnees
     * @return Devis La copie, en préparation.
     *
     * @throws ValidationException Si le devis est un avenant.
     */
    public function dupliquer(Devis $source, User $auteur, array $donnees): Devis
    {
        if ($source->devis_parent_id !== null) {
            throw ValidationException::withMessages([
                'devis' => 'Un avenant ne se duplique pas : il n\'a de sens qu\'avec son devis d\'origine.',
            ]);
        }

        return DB::transaction(function () use ($source, $auteur, $donnees): Devis {
            $copie = new Devis([
                'client_id' => $donnees['client_id'],
                'adresse_chantier_id' => $donnees['adresse_chantier_id'],
                'titre' => ($donnees['titre'] ?? null) ?: $source->titre,
                'portee' => ($donnees['portee'] ?? null) ?: 'prive',
                'auteur_id' => $auteur->getKey(),
                'date_devis' => now()->toDateString(),
                'validite_jours' => $source->validite_jours ?? 30,
                // Autre client : les notes ne suivent pas, elles peuvent parler du premier client.
                'notes' => (int) $donnees['client_id'] === (int) $source->client_id ? $source->notes : null,
            ]);
            $copie->date_expiration = $copie->date_devis->copy()->addDays($copie->validite_jours);
            $copie->save();
            $this->numerotation->attribuer($copie);

            // Copie indépendante : les lignes ne gardent pas de lien avec celles du devis copié.
            $this->versions->copierContenu($source, $copie, false);
            $copie->recalculerTotaux();

            // Comme tout devis neuf, la copie a sa propre affaire.
            $this->affaires->aLaCreation($copie, $auteur);

            activity()
                ->performedOn($copie)
                ->causedBy($auteur)
                ->event('created')
                ->withProperties(['duplique_de' => $source->getKey(), 'numero_source' => $source->numero])
                ->log(sprintf('Devis %s créé par duplication du devis %s.', $copie->numero, $source->numero));

            return $copie->refresh();
        });
    }
}
