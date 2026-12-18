<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tâche 3.13 : la table `work_progress_statements` de la Phase 1 (en anglais,
 * jamais utilisée, un seul pourcentage par chantier) laisse la place aux
 * tables `situations_travaux` et `situation_lignes` (règles du 18 décembre 2026).
 *
 * Une situation constate l'avancement de chaque ligne du devis, en
 * pourcentage cumulé. Elle calcule les travaux de la période.
 *
 * - supprimer un chantier n'efface plus ses situations : la base le refuse ;
 * - un numéro par chantier, attribué à la validation, jamais réutilisé ;
 * - un avancement ne recule pas, et ne dépasse pas 100 % ;
 * - la table `invoices` (Phase 1, tâche 3.14) suit : sa colonne s'appelle
 *   `situation_travaux_id`.
 */
return new class extends Migration
{
    /**
     * @return void
     *
     * @throws RuntimeException Si l'ancienne table contient des lignes.
     */
    public function up(): void
    {
        $existe = DB::selectOne("SELECT to_regclass('public.work_progress_statements') AS nom")->nom !== null;
        if ($existe && (int) DB::table('work_progress_statements')->count() > 0) {
            throw new RuntimeException("L'ancienne table work_progress_statements contient des lignes : à reprendre à la main avant la migration.");
        }

        foreach ($this->instructions() as $instruction) {
            DB::statement($instruction);
        }
    }

    /**
     * Retour : les nouvelles tables sont supprimées, l'ancienne table vide est recréée.
     *
     * @return void
     */
    public function down(): void
    {
        foreach ([
            'ALTER TABLE invoices DROP CONSTRAINT IF EXISTS invoices_situation_travaux_id_foreign',
            'ALTER TABLE invoices RENAME COLUMN situation_travaux_id TO work_progress_statement_id',
            'DROP TABLE IF EXISTS situation_lignes',
            'DROP TABLE IF EXISTS situations_travaux',
            'CREATE TABLE work_progress_statements ('
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id uuid NULL, '
                . 'construction_site_id bigint NOT NULL CONSTRAINT work_progress_statements_construction_site_id_foreign REFERENCES chantiers (id) ON DELETE CASCADE, '
                . 'statement_number integer NOT NULL, '
                . 'progress_percentage numeric(5,2) NOT NULL, '
                . 'amount_ht numeric(10,2) NOT NULL, '
                . 'statement_date date NOT NULL, '
                . "status varchar(255) NOT NULL DEFAULT 'a_emettre', "
                . 'notes text NULL, '
                . 'created_at timestamp(0) without time zone NULL, '
                . 'updated_at timestamp(0) without time zone NULL)',
            'CREATE INDEX work_progress_statements_tenant_id_index ON work_progress_statements (tenant_id)',
            'ALTER TABLE invoices ADD CONSTRAINT invoices_work_progress_statement_id_foreign FOREIGN KEY (work_progress_statement_id) REFERENCES work_progress_statements (id) ON DELETE SET NULL',
        ] as $instruction) {
            DB::statement($instruction);
        }
    }

    /**
     * @return list<string>
     */
    private function instructions(): array
    {
        $s = 'situations_travaux';
        $l = 'situation_lignes';
        $horodatage = 'timestamp(0) without time zone';
        $montant = 'numeric(12,2) NOT NULL DEFAULT 0';

        return [
            'ALTER TABLE invoices DROP CONSTRAINT IF EXISTS invoices_work_progress_statement_id_foreign',
            'DROP TABLE IF EXISTS work_progress_statements',
            "CREATE TABLE {$s} ("
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id varchar(255) NOT NULL REFERENCES tenants (id) ON DELETE CASCADE, '
                // Sans suppression en cascade : une pièce de facturation ne s'efface pas avec son chantier.
                . 'chantier_id bigint NOT NULL REFERENCES chantiers (id), '
                . 'numero integer NULL, '
                . "statut varchar(20) NOT NULL DEFAULT 'en_preparation', "
                . 'date_situation date NOT NULL, '
                . 'notes text NULL, '
                // Les montants : le marché, le cumul constaté, ce qui l'était déjà, et la période.
                . "marche_ht {$montant}, "
                . "cumul_ht {$montant}, "
                . "precedent_ht {$montant}, "
                . "periode_ht {$montant}, "
                . "periode_tva {$montant}, "
                . "periode_ttc {$montant}, "
                . 'avancement_pct numeric(5,2) NOT NULL DEFAULT 0, '
                . 'detail_tva json NULL, '
                . 'cree_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . "validee_le {$horodatage} NULL, "
                . 'validee_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . "annulee_le {$horodatage} NULL, "
                . 'annulee_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . 'annulee_motif text NULL, '
                . "created_at {$horodatage} NULL, "
                . "updated_at {$horodatage} NULL, "
                . "CONSTRAINT {$s}_statut_check CHECK (statut IN ('en_preparation', 'validee', 'annulee')), "
                // Une situation en préparation n'a pas encore de numéro ; une situation validée ou annulée en a un.
                . "CONSTRAINT {$s}_numero_check CHECK ((statut = 'en_preparation') = (numero IS NULL) AND (numero IS NULL OR numero > 0))"
                . ')',
            "CREATE INDEX {$s}_tenant_id_index ON {$s} (tenant_id)",
            "CREATE INDEX {$s}_chantier_index ON {$s} (tenant_id, chantier_id)",
            // Un numéro par chantier, jamais réutilisé.
            "CREATE UNIQUE INDEX {$s}_numero_unique ON {$s} (chantier_id, numero) WHERE numero IS NOT NULL",
            // Une seule situation en préparation à la fois par chantier.
            "CREATE UNIQUE INDEX {$s}_preparation_unique ON {$s} (chantier_id) WHERE statut = 'en_preparation'",
            "CREATE TABLE {$l} ("
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id varchar(255) NOT NULL REFERENCES tenants (id) ON DELETE CASCADE, '
                . "situation_id bigint NOT NULL REFERENCES {$s} (id) ON DELETE CASCADE, "
                . 'devis_id bigint NOT NULL REFERENCES devis (id), '
                . 'ligne_devis_id bigint NOT NULL REFERENCES lignes_devis (id), '
                . 'taux_tva numeric(5,2) NOT NULL, '
                // Le montant de la ligne au devis, remises comprises.
                . 'montant_ligne numeric(12,2) NOT NULL, '
                . 'pourcentage_precedent numeric(5,2) NOT NULL DEFAULT 0, '
                . 'pourcentage numeric(5,2) NOT NULL DEFAULT 0, '
                . 'montant_precedent numeric(12,2) NOT NULL DEFAULT 0, '
                . 'montant_cumul numeric(12,2) NOT NULL DEFAULT 0, '
                . "created_at {$horodatage} NULL, "
                . "updated_at {$horodatage} NULL, "
                // Un avancement cumulé ne recule pas, et ne dépasse pas 100 %.
                . "CONSTRAINT {$l}_pourcentage_check CHECK (pourcentage_precedent >= 0 AND pourcentage >= pourcentage_precedent AND pourcentage <= 100), "
                . "CONSTRAINT {$l}_ligne_unique UNIQUE (situation_id, ligne_devis_id)"
                . ')',
            "CREATE INDEX {$l}_tenant_id_index ON {$l} (tenant_id)",
            'ALTER TABLE invoices RENAME COLUMN work_progress_statement_id TO situation_travaux_id',
            "ALTER TABLE invoices ADD CONSTRAINT invoices_situation_travaux_id_foreign FOREIGN KEY (situation_travaux_id) REFERENCES {$s} (id) ON DELETE SET NULL",
        ];
    }
};
