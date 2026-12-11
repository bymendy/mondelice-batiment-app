<?php

namespace App\States\Chantier;

use App\Services\Chantiers\StatutsChantier;
use Spatie\ModelStates\State;
use Spatie\ModelStates\StateConfig;

/**
 * Machine à états du chantier (tâche 3.8, lot C2, règles du 11 décembre 2026).
 *
 * 15 statuts en 4 familles :
 *  - préparation : Créé, À planifier, Planifié, Confirmé, Prêt à démarrer ;
 *  - travaux : En cours, En pause, Bloqué, En attente de validation ;
 *  - fin : Terminé, Réceptionné, Soldé, SAV, Clos ;
 *  - arrêt : Annulé.
 *
 * La colonne `statut` de la table `chantiers` garde le nom du statut
 * (`cree`, `en_cours`...). Le modèle Chantier ne la convertit pas en objet :
 * le service ChangementStatutChantier demande à cette configuration si un
 * passage est permis (isTransitionAllowed avec les noms), comme pour le devis.
 * Tout passage absent d'ici est interdit.
 *
 * Les conditions (dates, responsable), les motifs et les confirmations ne
 * sont pas ici : voir ChangementStatutChantier.
 */
abstract class ChantierState extends State
{
    /**
     * Libellé lisible du statut.
     *
     * @return string
     */
    public function label(): string
    {
        return StatutsChantier::libelle((string) static::$name);
    }

    /**
     * Déclare le statut par défaut et la liste exhaustive des passages
     * autorisés (spatie/laravel-model-states).
     *
     * @return StateConfig
     */
    public static function config(): StateConfig
    {
        $preparation = [Cree::class, APlanifier::class, Planifie::class, Confirme::class, PretADemarrer::class];

        $config = parent::config()->default(Cree::class);

        // Préparation : on avance vers n'importe quel statut de préparation suivant,
        // ou directement vers « En cours » (un dépannage ne passe pas par chaque étape).
        foreach ($preparation as $rang => $depuis) {
            foreach (array_slice($preparation, $rang + 1) as $vers) {
                $config->allowTransition($depuis, $vers);
            }
            $config->allowTransition($depuis, EnCours::class);
        }

        return $config
            // Retour d'un pas en arrière (replanification), avec motif.
            ->allowTransition(Planifie::class, APlanifier::class)
            ->allowTransition(Confirme::class, Planifie::class)
            ->allowTransition(PretADemarrer::class, Confirme::class)
            // Interruptions : on y entre depuis « En cours », on en sort vers « En cours ».
            ->allowTransition(EnCours::class, EnPause::class)
            ->allowTransition(EnCours::class, Bloque::class)
            ->allowTransition([EnPause::class, Bloque::class], EnCours::class)
            // Fin des travaux.
            ->allowTransition(EnCours::class, EnAttenteValidation::class)
            ->allowTransition([EnCours::class, EnAttenteValidation::class], Termine::class)
            ->allowTransition(EnAttenteValidation::class, EnCours::class)
            // Réception, solde, service après-vente, clôture.
            ->allowTransition(Termine::class, Receptionne::class)
            ->allowTransition(Receptionne::class, Solde::class)
            ->allowTransition([Receptionne::class, Solde::class, Clos::class], Sav::class)
            ->allowTransition(Sav::class, Solde::class)
            ->allowTransition([Solde::class, Sav::class], Clos::class)
            // Annulation : tant que les travaux ne sont pas finis.
            ->allowTransition(array_merge($preparation, [EnCours::class, EnPause::class, Bloque::class]), Annule::class);
    }
}
