<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tâche 3.10, lot A1 : la table de la Phase 1 `purchase_orders` devient
 * `commandes_fournisseur`, alignée sur les règles du 15 décembre 2026.
 *
 * - renomme aussi la séquence et les index ;
 * - tenant_id passe de uuid à texte, obligatoire, avec clé étrangère vers
 *   `tenants` (comme `devis`, `chantiers`, `fournitures`) ; une ligne sans
 *   entreprise reprend celle de son fournisseur ;
 * - colonnes renommées : fournisseur_id, chantier_id, numero, statut,
 *   total_ht, commandee_le, livraison_prevue_le, recue_le ;
 * - le chantier devient facultatif (outillage, consommables d'atelier) ;
 * - les clés vers le fournisseur et le chantier ne suppriment plus en
 *   cascade : un fournisseur ou un chantier qui a des commandes ne s'efface
 *   plus de la base ;
 * - nouvelles colonnes : total_tva, total_ttc, lieu_livraison,
 *   reference_fournisseur, cree_par, suppression douce ;
 * - cinq statuts contrôlés par la base ; les anciennes valeurs deviennent
 *   « brouillon » ; un numéro unique par entreprise ;
 * - nouvelle table `commande_fournisseur_lignes` : les lignes de la commande.
 *
 * Les lignes existantes de l'ancienne table sont gardées.
 */
return new class extends Migration
{
    private const STATUTS = ['brouillon', 'commandee', 'recue_partiellement', 'recue', 'annulee'];

    /**
     * @return void
     *
     * @throws RuntimeException Si une ancienne commande n'a pas d'entreprise.
     */
    public function up(): void
    {
        foreach ($this->renommage() as $instruction) {
            DB::statement($instruction);
        }

        $orphelines = (int) DB::table('commandes_fournisseur')->whereNull('tenant_id')->count();
        if ($orphelines > 0) {
            throw new RuntimeException("{$orphelines} commande(s) sans entreprise dans l'ancienne table : à corriger avant la migration.");
        }

        foreach ($this->regles() as $instruction) {
            DB::statement($instruction);
        }
    }

    /**
     * Migration volontairement irréversible : des colonnes et des données
     * n'ont pas d'équivalent dans l'ancienne table.
     *
     * @return void
     *
     * @throws RuntimeException Toujours.
     */
    public function down(): void
    {
        throw new RuntimeException('Migration irréversible : `commandes_fournisseur` remplace `purchase_orders`.');
    }

    /**
     * Renommages et nouvelles colonnes.
     *
     * @return list<string>
     */
    private function renommage(): array
    {
        $t = 'commandes_fournisseur';

        return [
            "ALTER TABLE purchase_orders RENAME TO {$t}",
            "ALTER SEQUENCE IF EXISTS purchase_orders_id_seq RENAME TO {$t}_id_seq",
            "ALTER INDEX IF EXISTS purchase_orders_pkey RENAME TO {$t}_pkey",
            "ALTER INDEX IF EXISTS purchase_orders_tenant_id_index RENAME TO {$t}_tenant_id_index",
            // Les clés sont recréées plus bas, sans suppression en cascade.
            "ALTER TABLE {$t} DROP CONSTRAINT IF EXISTS purchase_orders_supplier_id_foreign",
            "ALTER TABLE {$t} DROP CONSTRAINT IF EXISTS purchase_orders_construction_site_id_foreign",
            "ALTER TABLE {$t} ALTER COLUMN tenant_id TYPE varchar(255) USING tenant_id::text",
            "ALTER TABLE {$t} RENAME COLUMN supplier_id TO fournisseur_id",
            "ALTER TABLE {$t} RENAME COLUMN construction_site_id TO chantier_id",
            "ALTER TABLE {$t} RENAME COLUMN order_number TO numero",
            "ALTER TABLE {$t} RENAME COLUMN status TO statut",
            "ALTER TABLE {$t} RENAME COLUMN amount_ht TO total_ht",
            "ALTER TABLE {$t} RENAME COLUMN ordered_at TO commandee_le",
            "ALTER TABLE {$t} RENAME COLUMN expected_delivery_at TO livraison_prevue_le",
            "ALTER TABLE {$t} RENAME COLUMN delivered_at TO recue_le",
            "ALTER TABLE {$t} ALTER COLUMN chantier_id DROP NOT NULL",
            "ALTER TABLE {$t} ALTER COLUMN total_ht TYPE numeric(12,2)",
            "ALTER TABLE {$t} ALTER COLUMN statut SET DEFAULT 'brouillon'",
            "ALTER TABLE {$t} ADD COLUMN total_tva numeric(12,2) NOT NULL DEFAULT 0",
            "ALTER TABLE {$t} ADD COLUMN total_ttc numeric(12,2) NOT NULL DEFAULT 0",
            "ALTER TABLE {$t} ADD COLUMN lieu_livraison varchar(255) NULL",
            "ALTER TABLE {$t} ADD COLUMN reference_fournisseur varchar(80) NULL",
            "ALTER TABLE {$t} ADD COLUMN cree_par bigint NULL",
            "ALTER TABLE {$t} ADD COLUMN deleted_at timestamp(0) without time zone NULL",
            // Lignes d'avant ce lot : l'entreprise est celle du fournisseur ; le TTC reprend le HT connu.
            "UPDATE {$t} c SET tenant_id = f.tenant_id FROM fournisseurs f WHERE f.id = c.fournisseur_id AND c.tenant_id IS NULL",
            sprintf("UPDATE {$t} SET statut = 'brouillon' WHERE statut NOT IN ('%s')", implode("', '", self::STATUTS)),
            "UPDATE {$t} SET total_ttc = total_ht",
        ];
    }

    /**
     * Contraintes, index et table des lignes.
     *
     * @return list<string>
     */
    private function regles(): array
    {
        $t = 'commandes_fournisseur';
        $l = 'commande_fournisseur_lignes';

        return [
            "ALTER TABLE {$t} ALTER COLUMN tenant_id SET NOT NULL",
            "ALTER TABLE {$t} ADD CONSTRAINT {$t}_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE",
            "ALTER TABLE {$t} ADD CONSTRAINT {$t}_fournisseur_id_foreign FOREIGN KEY (fournisseur_id) REFERENCES fournisseurs (id)",
            "ALTER TABLE {$t} ADD CONSTRAINT {$t}_chantier_id_foreign FOREIGN KEY (chantier_id) REFERENCES chantiers (id)",
            "ALTER TABLE {$t} ADD CONSTRAINT {$t}_cree_par_foreign FOREIGN KEY (cree_par) REFERENCES users (id) ON DELETE SET NULL",
            sprintf("ALTER TABLE {$t} ADD CONSTRAINT {$t}_statut_check CHECK (statut IN ('%s'))", implode("', '", self::STATUTS)),
            "ALTER TABLE {$t} ADD CONSTRAINT {$t}_totaux_check CHECK (total_ht >= 0 AND total_tva >= 0 AND total_ttc >= 0)",
            "ALTER TABLE {$t} ADD CONSTRAINT {$t}_dates_check CHECK (livraison_prevue_le IS NULL OR commandee_le IS NULL OR livraison_prevue_le >= commandee_le)",
            "CREATE UNIQUE INDEX {$t}_tenant_numero_unique ON {$t} (tenant_id, numero) WHERE numero IS NOT NULL",
            "CREATE INDEX {$t}_tenant_statut_index ON {$t} (tenant_id, statut)",
            "CREATE INDEX {$t}_tenant_fournisseur_index ON {$t} (tenant_id, fournisseur_id)",
            "CREATE INDEX {$t}_chantier_id_index ON {$t} (chantier_id)",
            "CREATE TABLE {$l} ("
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id varchar(255) NOT NULL REFERENCES tenants (id) ON DELETE CASCADE, '
                . "commande_fournisseur_id bigint NOT NULL REFERENCES {$t} (id) ON DELETE CASCADE, "
                . 'fourniture_id bigint NULL REFERENCES fournitures (id) ON DELETE SET NULL, '
                . 'designation varchar(255) NOT NULL, '
                . 'reference varchar(80) NULL, '
                . 'unite varchar(20) NOT NULL, '
                . 'quantite numeric(12,4) NOT NULL, '
                . 'prix_unitaire_ht numeric(12,4) NOT NULL, '
                . 'taux_tva numeric(5,2) NOT NULL DEFAULT 20, '
                . 'total_ht numeric(12,2) NOT NULL DEFAULT 0, '
                . 'ordre smallint NOT NULL DEFAULT 0, '
                . 'created_at timestamp(0) without time zone NULL, '
                . 'updated_at timestamp(0) without time zone NULL, '
                . "CONSTRAINT {$l}_valeurs_check CHECK (quantite > 0 AND prix_unitaire_ht >= 0 AND taux_tva >= 0 AND taux_tva <= 100 AND total_ht >= 0)"
                . ')',
            "CREATE INDEX {$l}_tenant_id_index ON {$l} (tenant_id)",
            "CREATE INDEX {$l}_commande_ordre_index ON {$l} (commande_fournisseur_id, ordre)",
            "CREATE INDEX {$l}_fourniture_id_index ON {$l} (fourniture_id)",
        ];
    }
};
