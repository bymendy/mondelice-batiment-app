<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tâche 3.15, lot A : la libération de la retenue de garantie (règles du 24 décembre 2026).
 *
 * L'échéance légale (un an après la réception) n'est pas enregistrée : elle
 * se calcule depuis la date de réception, qui peut être corrigée. La table
 * `chantiers` garde seulement ce qui ne se calcule pas :
 *  - une libération décidée à la main, ou née d'une caution bancaire ;
 *  - l'opposition du client, avec son motif, et le jour où elle a été levée ;
 *  - les alertes internes déjà envoyées (0 : aucune, 1 : préavis, 2 : libération).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'ALTER TABLE chantiers '
                . 'ADD COLUMN retenue_liberee_le date NULL, '
                . 'ADD COLUMN retenue_liberation_origine varchar(10) NULL, '
                . 'ADD COLUMN retenue_liberee_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . 'ADD COLUMN retenue_opposition boolean NOT NULL DEFAULT false, '
                . 'ADD COLUMN retenue_opposition_motif text NULL, '
                . 'ADD COLUMN retenue_opposition_le timestamp(0) without time zone NULL, '
                . 'ADD COLUMN retenue_opposition_levee_le date NULL, '
                . 'ADD COLUMN retenue_alerte_niveau smallint NOT NULL DEFAULT 0',
            // Une libération enregistrée a son origine : décidée à la main, ou née d'une caution.
            'ALTER TABLE chantiers ADD CONSTRAINT chantiers_retenue_liberation_check '
                . "CHECK ((retenue_liberee_le IS NULL) = (retenue_liberation_origine IS NULL) AND (retenue_liberation_origine IS NULL OR retenue_liberation_origine IN ('manuelle', 'caution')))",
            // Une opposition a son motif ; sans opposition, pas de motif.
            'ALTER TABLE chantiers ADD CONSTRAINT chantiers_retenue_opposition_check '
                . 'CHECK (retenue_opposition = (retenue_opposition_motif IS NOT NULL) AND retenue_alerte_niveau BETWEEN 0 AND 2)',
        ] as $instruction) {
            DB::statement($instruction);
        }
    }

    public function down(): void
    {
        foreach ([
            'ALTER TABLE chantiers DROP CONSTRAINT IF EXISTS chantiers_retenue_opposition_check',
            'ALTER TABLE chantiers DROP CONSTRAINT IF EXISTS chantiers_retenue_liberation_check',
            'ALTER TABLE chantiers DROP COLUMN IF EXISTS retenue_liberee_le, DROP COLUMN IF EXISTS retenue_liberation_origine, '
                . 'DROP COLUMN IF EXISTS retenue_liberee_par, DROP COLUMN IF EXISTS retenue_opposition, DROP COLUMN IF EXISTS retenue_opposition_motif, '
                . 'DROP COLUMN IF EXISTS retenue_opposition_le, DROP COLUMN IF EXISTS retenue_opposition_levee_le, DROP COLUMN IF EXISTS retenue_alerte_niveau',
        ] as $instruction) {
            DB::statement($instruction);
        }
    }
};
