<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tâche 3.11, lot PL1 : la table `interventions` de la Phase 1 est alignée
 * sur les règles du 18 décembre 2026.
 *
 * Une intervention = une personne, un chantier, un créneau.
 *
 * - tenant_id passe de uuid à texte, obligatoire, avec clé étrangère vers
 *   `tenants` ; une ligne sans entreprise reprend celle de son chantier ;
 * - colonnes renommées : chantier_id, utilisateur_id, statut, debut_le, fin_le ;
 * - supprimer un chantier n'efface plus ses interventions en cascade : la
 *   base le refuse (les pointages d'heures y seront rattachés) ;
 * - trois statuts contrôlés par la base : planifiée, réalisée, annulée ;
 * - la fin vient après le début ;
 * - nouvelles colonnes : auteur, annulation (date, auteur, motif), réalisation.
 *
 * La table `time_entries` (pointages, tâche 3.12) garde son lien : il suit.
 */
return new class extends Migration
{
    /**
     * @return void
     *
     * @throws RuntimeException Si une ancienne intervention n'a pas d'entreprise.
     */
    public function up(): void
    {
        foreach ($this->avant() as $instruction) {
            DB::statement($instruction);
        }

        $orphelines = (int) DB::table('interventions')->whereNull('tenant_id')->count();
        if ($orphelines > 0) {
            throw new RuntimeException("{$orphelines} intervention(s) sans entreprise dans l'ancienne table : à corriger avant la migration.");
        }

        foreach ($this->apres() as $instruction) {
            DB::statement($instruction);
        }
    }

    /**
     * Migration volontairement irréversible : des colonnes et des règles
     * n'ont pas d'équivalent dans l'ancienne table.
     *
     * @return void
     *
     * @throws RuntimeException Toujours.
     */
    public function down(): void
    {
        throw new RuntimeException('Migration irréversible : la table `interventions` a été reprise (tâche 3.11).');
    }

    /**
     * @return list<string>
     */
    private function avant(): array
    {
        $t = 'interventions';

        return [
            "ALTER TABLE {$t} DROP CONSTRAINT IF EXISTS {$t}_construction_site_id_foreign",
            "ALTER TABLE {$t} DROP CONSTRAINT IF EXISTS {$t}_assigned_user_id_foreign",
            "ALTER TABLE {$t} ALTER COLUMN tenant_id TYPE varchar(255) USING tenant_id::text",
            "ALTER TABLE {$t} RENAME COLUMN construction_site_id TO chantier_id",
            "ALTER TABLE {$t} RENAME COLUMN assigned_user_id TO utilisateur_id",
            "ALTER TABLE {$t} RENAME COLUMN status TO statut",
            "ALTER TABLE {$t} RENAME COLUMN scheduled_start_at TO debut_le",
            "ALTER TABLE {$t} RENAME COLUMN scheduled_end_at TO fin_le",
            // Une ligne d'avant ce lot reprend l'entreprise de son chantier.
            "UPDATE {$t} i SET tenant_id = c.tenant_id FROM chantiers c WHERE c.id = i.chantier_id AND i.tenant_id IS NULL",
            // Les anciens statuts inconnus et les créneaux inversés sont remis d'aplomb.
            "UPDATE {$t} SET statut = 'planifiee' WHERE statut NOT IN ('planifiee', 'realisee', 'annulee')",
            "UPDATE {$t} SET fin_le = debut_le + interval '1 hour' WHERE fin_le <= debut_le",
        ];
    }

    /**
     * @return list<string>
     */
    private function apres(): array
    {
        $t = 'interventions';
        $horodatage = 'timestamp(0) without time zone NULL';

        return [
            "ALTER TABLE {$t} ALTER COLUMN tenant_id SET NOT NULL",
            "ALTER TABLE {$t} ALTER COLUMN statut SET DEFAULT 'planifiee'",
            "ALTER TABLE {$t} ADD COLUMN cree_par bigint NULL",
            "ALTER TABLE {$t} ADD COLUMN realisee_le {$horodatage}",
            "ALTER TABLE {$t} ADD COLUMN annulee_le {$horodatage}",
            "ALTER TABLE {$t} ADD COLUMN annulee_par bigint NULL",
            "ALTER TABLE {$t} ADD COLUMN annulee_motif text NULL",
            "ALTER TABLE {$t} ADD CONSTRAINT {$t}_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE",
            // Sans suppression en cascade : un chantier qui a des interventions ne s'efface pas.
            "ALTER TABLE {$t} ADD CONSTRAINT {$t}_chantier_id_foreign FOREIGN KEY (chantier_id) REFERENCES chantiers (id)",
            "ALTER TABLE {$t} ADD CONSTRAINT {$t}_utilisateur_id_foreign FOREIGN KEY (utilisateur_id) REFERENCES users (id) ON DELETE SET NULL",
            "ALTER TABLE {$t} ADD CONSTRAINT {$t}_cree_par_foreign FOREIGN KEY (cree_par) REFERENCES users (id) ON DELETE SET NULL",
            "ALTER TABLE {$t} ADD CONSTRAINT {$t}_annulee_par_foreign FOREIGN KEY (annulee_par) REFERENCES users (id) ON DELETE SET NULL",
            "ALTER TABLE {$t} ADD CONSTRAINT {$t}_statut_check CHECK (statut IN ('planifiee', 'realisee', 'annulee'))",
            "ALTER TABLE {$t} ADD CONSTRAINT {$t}_creneau_check CHECK (fin_le > debut_le)",
            "CREATE INDEX {$t}_personne_index ON {$t} (tenant_id, utilisateur_id, debut_le)",
            "CREATE INDEX {$t}_chantier_index ON {$t} (tenant_id, chantier_id, debut_le)",
        ];
    }
};
