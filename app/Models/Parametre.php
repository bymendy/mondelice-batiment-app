<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Reglage propre a une entreprise cliente (tache 3.4 bis).
 *
 * Usage :
 *   Parametre::lire('commercial_peut_modifier_bibliotheque');       // false par defaut (10 novembre 2026)
 *   Parametre::ecrire('commercial_peut_modifier_bibliotheque', false);
 *
 * Seules les cles declarees dans DEFINITIONS sont acceptees.
 *
 * @property string $cle
 * @property mixed $valeur
 */
class Parametre extends Model
{
    use BelongsToTenant;

    protected $table = 'parametres';

    protected $fillable = ['cle', 'valeur'];

    protected $casts = ['valeur' => 'json'];

    /**
     * Reglages connus : libelle affiche, valeur par defaut, regle de
     * validation Laravel. Pour ajouter un reglage, l'ajouter ici.
     *
     * @var array<string, array{libelle: string, defaut: mixed, regle: string}>
     */
    public const DEFINITIONS = [
        'commercial_peut_modifier_bibliotheque' => [
            'libelle' => 'Le Commercial peut créer et modifier les articles de la Bibliothèque de prix',
            'defaut' => false,
            'regle' => 'boolean',
        ],
        'marge_fournitures_defaut' => [
            'libelle' => 'Marge par défaut sur les fournitures (en % du prix de vente), utilisée quand on ne saisit que le prix d\'achat',
            'defaut' => null,
            'regle' => 'nullable|numeric|min:0|max:99.99',
        ],
        'tva_defaut' => [
            'libelle' => 'Taux de TVA par défaut des nouveaux devis (en %)',
            'defaut' => 20,
            'regle' => 'numeric|min:0|max:100',
        ],
        'import_ecart_prix_pct' => [
            'libelle' => 'Import de catalogue : écart de prix (en %) au-delà duquel une ligne attend une validation',
            'defaut' => 20,
            'regle' => 'numeric|min:0|max:1000',
        ],
        'frais_generaux_fournitures' => [
            'libelle' => 'Frais généraux sur les fournitures (en % du prix d\'achat), ajoutés au prix de revient',
            'defaut' => 0,
            'regle' => 'numeric|min:0|max:100',
        ],
        'niveau_prestation_defaut' => [
            'libelle' => 'Niveau de prestation par défaut des nouveaux devis (économique, standard ou haut de gamme)',
            'defaut' => 'standard',
            'regle' => 'in:economique,standard,haut_de_gamme',
        ],
        'marge_zone_orange_points' => [
            'libelle' => 'Indicateur de marge du devis : largeur de la zone orange au-dessus du seuil (en points de marge)',
            'defaut' => 5,
            'regle' => 'numeric|min:0|max:50',
            'permission' => 'parametres.seuils',
        ],
        'alertes_seuil_delai_heures' => [
            'libelle' => 'Alertes de seuil : durée (en heures) pendant laquelle les refus d\'une même personne sur un même devis sont regroupés dans une seule alerte',
            'defaut' => 24,
            'regle' => 'integer|min:1|max:720',
            'permission' => 'parametres.seuils',
        ],
        'relance_devis_1_jours' => [
            'libelle' => 'Relance des devis : nombre de jours après l\'envoi avant l\'alerte « première relance à faire »',
            'defaut' => 3,
            'regle' => 'integer|min:1|max:90',
            'permission' => 'pipeline.parametrer',
        ],
        'relance_devis_2_jours' => [
            'libelle' => 'Relance des devis : nombre de jours après l\'envoi avant l\'alerte « deuxième relance à faire »',
            'defaut' => 7,
            'regle' => 'integer|min:1|max:90',
            'permission' => 'pipeline.parametrer',
        ],
        'relance_devis_3_jours' => [
            'libelle' => 'Relance des devis : nombre de jours après l\'envoi avant la dernière alerte « appeler le client ou clore l\'affaire »',
            'defaut' => 10,
            'regle' => 'integer|min:1|max:180',
            'permission' => 'pipeline.parametrer',
        ],
        'devis_alerte_fin_validite_jours' => [
            'libelle' => 'Fin de validité des devis : nombre de jours avant la date de fin pour alerter l\'auteur du devis',
            'defaut' => 5,
            'regle' => 'integer|min:0|max:60',
            'permission' => 'pipeline.parametrer',
        ],
        'derogation_expiration_jours' => [
            'libelle' => 'Dérogations : nombre de jours sans réponse après lequel une demande expire',
            'defaut' => 7,
            'regle' => 'integer|min:1|max:90',
            'permission' => 'pipeline.parametrer',
        ],
        // Tache 3.10, lot A5 (16 decembre 2026) : qui voit et qui gere l'outillage. La Direction voit et
        // gere toujours ; elle seule modifie ces reglages (parametres.seuils). Gerer suppose voir.
        'outillage_voir_commercial' => [
            'libelle' => 'Outillage : le rôle Commercial voit l\'outillage',
            'defaut' => false,
            'regle' => 'boolean',
            'permission' => 'parametres.seuils',
        ],
        'outillage_voir_conducteur' => [
            'libelle' => 'Outillage : le rôle Conducteur de travaux voit l\'outillage',
            'defaut' => true,
            'regle' => 'boolean',
            'permission' => 'parametres.seuils',
        ],
        'outillage_voir_administratif' => [
            'libelle' => 'Outillage : le rôle Administratif voit l\'outillage',
            'defaut' => true,
            'regle' => 'boolean',
            'permission' => 'parametres.seuils',
        ],
        'outillage_voir_rh' => [
            'libelle' => 'Outillage : le rôle Ressources Humaines voit l\'outillage',
            'defaut' => false,
            'regle' => 'boolean',
            'permission' => 'parametres.seuils',
        ],
        'outillage_gerer_commercial' => [
            'libelle' => 'Outillage : le rôle Commercial gère l\'outillage',
            'defaut' => false,
            'regle' => 'boolean',
            'permission' => 'parametres.seuils',
        ],
        'outillage_gerer_conducteur' => [
            'libelle' => 'Outillage : le rôle Conducteur de travaux gère l\'outillage',
            'defaut' => true,
            'regle' => 'boolean',
            'permission' => 'parametres.seuils',
        ],
        'outillage_gerer_administratif' => [
            'libelle' => 'Outillage : le rôle Administratif gère l\'outillage',
            'defaut' => false,
            'regle' => 'boolean',
            'permission' => 'parametres.seuils',
        ],
        'outillage_gerer_rh' => [
            'libelle' => 'Outillage : le rôle Ressources Humaines gère l\'outillage',
            'defaut' => false,
            'regle' => 'boolean',
            'permission' => 'parametres.seuils',
        ],
        // Tache 3.11, lot PL2 (18 decembre 2026) : l'heure ou se coupe une demi-journee de conge.
        // Chaque conge garde l'heure en vigueur le jour de sa demande.
        'conges_heure_coupure' => [
            'libelle' => 'Congés : heure de coupure d\'une demi-journée (« le matin seulement » libère la personne à partir de cette heure)',
            'defaut' => '12:00',
            'regle' => 'in:11:00,11:30,12:00,12:30,13:00,13:30,14:00',
        ],
        // Tache 3.14, lot B (23 decembre 2026) : les rappels de reglement des factures (decision du 16 novembre 2026).
        'rappels_reglement_actifs' => [
            'libelle' => 'Factures : envoyer des rappels quand un règlement n\'est pas saisi',
            'defaut' => true,
            'regle' => 'boolean',
        ],
        'rappels_reglement_delai_jours' => [
            'libelle' => 'Factures : nombre de jours après l\'échéance avant le premier rappel de règlement',
            'defaut' => 15,
            'regle' => 'integer|min:0|max:180',
        ],
        // Tâche 3.14, lot D1 (choix B du 27 décembre 2026).
        'factures_descriptifs' => [
            'libelle' => 'Factures : imprimer le descriptif complet de chaque ligne (sinon, les titres seuls)',
            'defaut' => true,
            'regle' => 'boolean',
        ],
    ];

    /**
     * Lit un reglage pour le tenant courant.
     *
     * @param string $cle Cle declaree dans DEFINITIONS.
     * @return mixed Valeur enregistree, ou valeur par defaut.
     *
     * @throws \InvalidArgumentException Si la cle est inconnue.
     * @throws \RuntimeException Si aucun tenant courant n'est identifie
     *                            (evite de lire le reglage d'une autre entreprise).
     */
    public static function lire(string $cle): mixed
    {
        self::verifier($cle);

        $ligne = static::query()->where('cle', $cle)->first();

        return $ligne ? $ligne->valeur : self::DEFINITIONS[$cle]['defaut'];
    }

    /**
     * Enregistre un reglage pour le tenant courant (cree ou remplace).
     *
     * @param string $cle Cle declaree dans DEFINITIONS.
     * @param mixed $valeur Nouvelle valeur (deja validee par l'appelant).
     * @return self
     *
     * @throws \InvalidArgumentException Si la cle est inconnue.
     * @throws \RuntimeException Si aucun tenant courant n'est identifie.
     */
    public static function ecrire(string $cle, mixed $valeur): self
    {
        self::verifier($cle);

        // Remettre un reglage facultatif a null = supprimer sa ligne : la valeur par defaut reprend.
        if ($valeur === null) {
            static::query()->where('cle', $cle)->delete();

            $vide = new static(['cle' => $cle]);
            $vide->valeur = null;

            self::apresEcriture($cle);

            return $vide;
        }

        $ligne = static::query()->firstOrNew(['cle' => $cle]);
        $ligne->valeur = $valeur;
        $ligne->save();
        self::apresEcriture($cle);

        return $ligne;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private static function verifier(string $cle): void
    {
        if (! array_key_exists($cle, self::DEFINITIONS)) {
            throw new \InvalidArgumentException("Reglage inconnu : {$cle}");
        }

        if (! tenant_id()) {
            throw new \RuntimeException('Aucun tenant courant : impossible de lire ou ecrire un reglage.');
        }
    }

    /**
     * Apres l'ecriture d'un reglage de chiffrage des fournitures (lot F2a) :
     * les fournitures a prix calcule sont recalculees, puis leurs articles.
     *
     * @param string $cle
     * @return void
     */
    private static function apresEcriture(string $cle): void
    {
        // Lot PL2 : un changement de l'heure de coupure des conges est ecrit au journal.
        if ($cle === 'conges_heure_coupure') {
            activity()
                ->causedBy(auth()->user())
                ->event('reglage_conges')
                ->withProperties(['cle' => $cle, 'valeur' => self::lire($cle)])
                ->log('Heure de coupure d\'une demi-journée de congé modifiée.');
        }

        // Lot B des factures : un changement des rappels de reglement est ecrit au journal.
        if (str_starts_with($cle, 'rappels_reglement_')) {
            activity()
                ->causedBy(auth()->user())
                ->event('reglage_rappels')
                ->withProperties(['cle' => $cle, 'valeur' => self::lire($cle)])
                ->log('Rappels de règlement modifiés : ' . self::DEFINITIONS[$cle]['libelle'] . '.');
        }

        // Lot A5 : un changement des droits sur l'outillage est ecrit au journal.
        if (str_starts_with($cle, 'outillage_')) {
            activity()
                ->causedBy(auth()->user())
                ->event('reglage_outillage')
                ->withProperties(['cle' => $cle, 'valeur' => self::lire($cle)])
                ->log('Droits sur l\'outillage modifiés : ' . self::DEFINITIONS[$cle]['libelle'] . '.');
        }

        if (in_array($cle, ['frais_generaux_fournitures', 'marge_fournitures_defaut'], true)) {
            \App\Services\Bibliotheque\PrixVenteFourniture::oublier();
            \App\Services\Bibliotheque\RecalculFournitures::apresChangementDeReglage();
        }
    }
}
