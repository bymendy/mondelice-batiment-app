<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tâche 3.10, lot A5 : l'outillage (règles du 16 décembre 2026).
 *
 * - `outils` : une fiche par outil, suivie à l'unité. Numéro interne
 *   (OU-0001), état (en service, en panne, en réparation, perdu, au rebut),
 *   place (dépôt, chantier, personne, réparation), contrôle périodique ;
 * - `outil_evenements` : l'historique d'un outil. Mouvements (sortie,
 *   retour, envoi en réparation), changements d'état (panne, remise en
 *   service, perte, outil retrouvé, mise au rebut) et contrôles. Un
 *   événement ne se modifie pas et ne s'efface pas.
 */
return new class extends Migration
{
    /**
     * @return void
     */
    public function up(): void
    {
        foreach ($this->instructions() as $instruction) {
            DB::statement($instruction);
        }
    }

    /**
     * @return void
     */
    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS outil_evenements');
        DB::statement('DROP TABLE IF EXISTS outils');
    }

    /**
     * @return list<string>
     */
    private function instructions(): array
    {
        $o = 'outils';
        $e = 'outil_evenements';
        $horodatage = 'timestamp(0) without time zone NULL';
        $etats = "'en_service', 'en_panne', 'en_reparation', 'perdu', 'rebut'";
        $places = "'depot', 'chantier', 'personne', 'reparation'";

        return [
            "CREATE TABLE {$o} ("
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id varchar(255) NOT NULL REFERENCES tenants (id) ON DELETE CASCADE, '
                . 'numero varchar(20) NULL, '
                . 'designation varchar(255) NOT NULL, '
                . 'marque varchar(120) NULL, '
                . 'modele varchar(120) NULL, '
                . 'numero_serie varchar(120) NULL, '
                . 'categorie varchar(120) NULL, '
                . 'date_achat date NULL, '
                . 'prix_achat_ht numeric(12,2) NULL, '
                . 'fournisseur_id bigint NULL REFERENCES fournisseurs (id), '
                . 'commande_fournisseur_ligne_id bigint NULL REFERENCES commande_fournisseur_lignes (id) ON DELETE SET NULL, '
                . 'notes text NULL, '
                . "etat varchar(20) NOT NULL DEFAULT 'en_service', "
                . "place varchar(20) NOT NULL DEFAULT 'depot', "
                . 'chantier_id bigint NULL REFERENCES chantiers (id), '
                . 'detenteur_id bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . 'reparateur varchar(160) NULL, '
                . 'controle_periodicite_mois smallint NULL, '
                . 'prochain_controle_le date NULL, '
                . 'cree_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . "created_at {$horodatage}, "
                . "updated_at {$horodatage}, "
                . "deleted_at {$horodatage}, "
                . "CONSTRAINT {$o}_etat_check CHECK (etat IN ({$etats})), "
                . "CONSTRAINT {$o}_place_check CHECK (place IN ({$places})), "
                // Sur un chantier, le chantier est nommé ; ailleurs, il ne l'est pas. Un détenteur n'existe que chez une personne.
                . "CONSTRAINT {$o}_lieu_check CHECK ((place = 'chantier') = (chantier_id IS NOT NULL) AND (place = 'personne' OR detenteur_id IS NULL)), "
                . "CONSTRAINT {$o}_valeurs_check CHECK ((prix_achat_ht IS NULL OR prix_achat_ht >= 0) "
                . 'AND (controle_periodicite_mois IS NULL OR controle_periodicite_mois BETWEEN 1 AND 120))'
                . ')',
            "CREATE INDEX {$o}_tenant_id_index ON {$o} (tenant_id)",
            "CREATE UNIQUE INDEX {$o}_numero_unique ON {$o} (tenant_id, numero)",
            // Un numéro de série ne sert qu'une fois dans l'entreprise (les fiches supprimées ne comptent pas).
            "CREATE UNIQUE INDEX {$o}_numero_serie_unique ON {$o} (tenant_id, lower(numero_serie)) WHERE numero_serie IS NOT NULL AND deleted_at IS NULL",
            "CREATE INDEX {$o}_chantier_index ON {$o} (chantier_id)",
            "CREATE INDEX {$o}_detenteur_index ON {$o} (detenteur_id)",
            "CREATE TABLE {$e} ("
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id varchar(255) NOT NULL REFERENCES tenants (id) ON DELETE CASCADE, '
                . "outil_id bigint NOT NULL REFERENCES {$o} (id) ON DELETE CASCADE, "
                . 'type varchar(30) NOT NULL, '
                . 'date_evenement date NOT NULL, '
                . 'etat_avant varchar(20) NOT NULL, '
                . 'etat_apres varchar(20) NOT NULL, '
                . 'place_avant varchar(20) NOT NULL, '
                . 'place_apres varchar(20) NOT NULL, '
                . 'chantier_id bigint NULL REFERENCES chantiers (id), '
                . 'detenteur_id bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . 'reparateur varchar(160) NULL, '
                . 'resultat varchar(20) NULL, '
                . 'note text NULL, '
                . 'cree_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . "created_at {$horodatage}, "
                . "updated_at {$horodatage}, "
                . "CONSTRAINT {$e}_type_check CHECK (type IN ('sortie', 'retour', 'reparation', 'panne', 'remise_en_service', 'perte', 'retrouve', 'rebut', 'controle')), "
                . "CONSTRAINT {$e}_etats_check CHECK (etat_avant IN ({$etats}) AND etat_apres IN ({$etats}) AND place_avant IN ({$places}) AND place_apres IN ({$places})), "
                . "CONSTRAINT {$e}_resultat_check CHECK ((type = 'controle') = (resultat IS NOT NULL) AND (resultat IS NULL OR resultat IN ('conforme', 'a_surveiller', 'non_conforme')))"
                . ')',
            "CREATE INDEX {$e}_tenant_id_index ON {$e} (tenant_id)",
            "CREATE INDEX {$e}_outil_index ON {$e} (outil_id, id)",
        ];
    }
};
