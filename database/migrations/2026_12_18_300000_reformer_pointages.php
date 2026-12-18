<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tâche 3.12 : la table `time_entries` de la Phase 1 (en anglais, jamais
 * utilisée) laisse la place à la table `pointages` (règles du 18 décembre 2026).
 *
 * Un pointage = une personne, un chantier, un jour, des heures.
 *
 * - un pointage n'est jamais modifié ni effacé : il est corrigé par un
 *   nouveau pointage (l'ancien pointe vers lui), ou annulé avec un motif ;
 * - supprimer une intervention, un chantier ou un utilisateur n'efface plus
 *   de pointages : la base le refuse ;
 * - la base contrôle elle-même les statuts, les durées et la clôture.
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
        $existe = DB::selectOne("SELECT to_regclass('public.time_entries') AS nom")->nom !== null;
        if ($existe && (int) DB::table('time_entries')->count() > 0) {
            throw new RuntimeException("L'ancienne table time_entries contient des lignes : à reprendre à la main avant la migration.");
        }

        foreach ($this->instructions() as $instruction) {
            DB::statement($instruction);
        }
    }

    /**
     * Retour : la table `pointages` est supprimée, l'ancienne table vide est recréée.
     *
     * @return void
     */
    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS pointages');
        DB::statement(
            'CREATE TABLE IF NOT EXISTS time_entries ('
            . 'id bigserial PRIMARY KEY, '
            . 'tenant_id uuid NULL, '
            . 'intervention_id bigint NOT NULL REFERENCES interventions (id) ON DELETE CASCADE, '
            . 'user_id bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE, '
            . 'started_at timestamp(0) without time zone NOT NULL, '
            . 'ended_at timestamp(0) without time zone NULL, '
            . 'duration_hours numeric(5,2) NULL, '
            . 'notes text NULL, '
            . 'created_at timestamp(0) without time zone NULL, '
            . 'updated_at timestamp(0) without time zone NULL)'
        );
        DB::statement('CREATE INDEX IF NOT EXISTS time_entries_tenant_id_index ON time_entries (tenant_id)');
    }

    /**
     * @return list<string>
     */
    private function instructions(): array
    {
        $t = 'pointages';
        $horodatage = 'timestamp(0) without time zone';

        return [
            'DROP TABLE IF EXISTS time_entries',
            "CREATE TABLE {$t} ("
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id varchar(255) NOT NULL REFERENCES tenants (id) ON DELETE CASCADE, '
                // Sans suppression en cascade : des heures de travail ne s'effacent pas.
                . 'utilisateur_id bigint NOT NULL REFERENCES users (id), '
                . 'chantier_id bigint NOT NULL REFERENCES chantiers (id), '
                . 'intervention_id bigint NULL REFERENCES interventions (id), '
                . "statut varchar(20) NOT NULL DEFAULT 'actif', "
                . 'jour date NOT NULL, '
                . "debut_le {$horodatage} NOT NULL, "
                . "fin_le {$horodatage} NOT NULL, "
                . 'pause_minutes integer NOT NULL DEFAULT 0, '
                . 'duree_minutes integer NOT NULL, '
                . 'note text NULL, '
                . 'saisi_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . 'signale_longue_journee boolean NOT NULL DEFAULT false, '
                . 'pendant_conge boolean NOT NULL DEFAULT false, '
                // Le pointage qui remplace celui-ci, après une correction.
                . "remplace_par_id bigint NULL REFERENCES {$t} (id), "
                . "clos_le {$horodatage} NULL, "
                . 'clos_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . 'clos_motif text NULL, '
                . "created_at {$horodatage} NULL, "
                . "updated_at {$horodatage} NULL, "
                . "CONSTRAINT {$t}_statut_check CHECK (statut IN ('actif', 'corrige', 'annule')), "
                // 16 heures au plus ; la pause ne peut pas être négative ; la fin vient après le début.
                . "CONSTRAINT {$t}_duree_check CHECK (fin_le > debut_le AND pause_minutes >= 0 AND duree_minutes > 0 AND duree_minutes <= 960), "
                // Un pointage actif n'est pas clos ; un pointage corrigé pointe vers son remplaçant ; un pointage annulé, non.
                . "CONSTRAINT {$t}_cloture_check CHECK ("
                . "(statut <> 'actif' OR (clos_le IS NULL AND remplace_par_id IS NULL)) "
                . "AND (statut <> 'annule' OR (clos_le IS NOT NULL AND remplace_par_id IS NULL)) "
                . "AND (statut <> 'corrige' OR (clos_le IS NOT NULL AND remplace_par_id IS NOT NULL)))"
                . ')',
            "CREATE INDEX {$t}_tenant_id_index ON {$t} (tenant_id)",
            "CREATE INDEX {$t}_personne_index ON {$t} (tenant_id, utilisateur_id, jour)",
            "CREATE INDEX {$t}_chantier_index ON {$t} (tenant_id, chantier_id, jour)",
            "CREATE INDEX {$t}_intervention_index ON {$t} (intervention_id)",
            "CREATE INDEX {$t}_remplace_par_index ON {$t} (remplace_par_id)",
        ];
    }
};
