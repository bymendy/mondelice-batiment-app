<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tâche 3.11, lot PL2 : les demandes de congés (règles du 18 décembre 2026).
 *
 * Une demande couvre une période, du premier au dernier jour, avec une
 * demi-journée possible au début (l'après-midi seulement) et à la fin (le
 * matin seulement). `debut_le` et `fin_le` sont les instants correspondants,
 * pour comparer un congé aux créneaux des interventions.
 *
 * Quatre types, sans type « maladie » : une donnée de santé n'est pas
 * stockée sans nécessité.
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
        DB::statement('DROP TABLE IF EXISTS conges');
    }

    /**
     * @return list<string>
     */
    private function instructions(): array
    {
        $t = 'conges';
        $horodatage = 'timestamp(0) without time zone';

        return [
            "CREATE TABLE {$t} ("
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id varchar(255) NOT NULL REFERENCES tenants (id) ON DELETE CASCADE, '
                . 'utilisateur_id bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE, '
                . 'type varchar(30) NOT NULL, '
                . 'premier_jour date NOT NULL, '
                . 'dernier_jour date NOT NULL, '
                . 'debut_apres_midi boolean NOT NULL DEFAULT false, '
                . 'fin_matin boolean NOT NULL DEFAULT false, '
                . "debut_le {$horodatage} NOT NULL, "
                . "fin_le {$horodatage} NOT NULL, "
                . 'commentaire text NULL, '
                . "statut varchar(30) NOT NULL DEFAULT 'en_attente', "
                . 'saisi_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . 'decide_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . "decide_le {$horodatage} NULL, "
                . 'validation_directe boolean NOT NULL DEFAULT false, '
                . 'refus_motif text NULL, '
                . "annulation_demandee_le {$horodatage} NULL, "
                . "annulee_le {$horodatage} NULL, "
                . 'annulee_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . 'annulee_motif text NULL, '
                . "created_at {$horodatage} NULL, "
                . "updated_at {$horodatage} NULL, "
                . "CONSTRAINT {$t}_type_check CHECK (type IN ('conge_paye', 'sans_solde', 'recuperation', 'autre')), "
                . "CONSTRAINT {$t}_statut_check CHECK (statut IN ('en_attente', 'validee', 'refusee', 'annulee', 'annulee_apres_validation')), "
                // Le dernier jour vient le même jour ou après le premier ; sur une seule journée, pas deux demi-journées qui s'annulent.
                . "CONSTRAINT {$t}_periode_check CHECK (dernier_jour >= premier_jour AND fin_le > debut_le "
                . 'AND NOT (dernier_jour = premier_jour AND debut_apres_midi AND fin_matin)), '
                // Seul un congé validé peut porter une demande d'annulation.
                . "CONSTRAINT {$t}_annulation_check CHECK (annulation_demandee_le IS NULL OR statut = 'validee')"
                . ')',
            "CREATE INDEX {$t}_tenant_id_index ON {$t} (tenant_id)",
            "CREATE INDEX {$t}_personne_index ON {$t} (tenant_id, utilisateur_id, debut_le)",
            "CREATE INDEX {$t}_statut_index ON {$t} (tenant_id, statut)",
        ];
    }
};
