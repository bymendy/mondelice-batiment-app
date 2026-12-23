<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tâche 3.14, lot C : la retenue de garantie (règles du 23 décembre 2026).
 *
 * - l'entreprise règle son taux habituel et sa base de calcul (HT ou TTC) ;
 * - chaque devis porte son taux et son type de marché ; les devis existants
 *   restent à zéro : ils ne prévoyaient pas de retenue ;
 * - le chantier dit si la retenue est remplacée par une caution bancaire ;
 * - la facture garde le taux, la base et le montant retenu.
 *
 * Le taux ne dépasse jamais 5 % : la base le refuse.
 */
return new class extends Migration
{
    /**
     * @return void
     */
    public function up(): void
    {
        foreach ([
            'ALTER TABLE conditions_reglement '
                . 'ADD COLUMN retenue_garantie_pct numeric(4,2) NULL, '
                . "ADD COLUMN retenue_garantie_base varchar(3) NOT NULL DEFAULT 'ttc'",
            'ALTER TABLE conditions_reglement ADD CONSTRAINT conditions_reglement_retenue_check '
                . "CHECK ((retenue_garantie_pct IS NULL OR retenue_garantie_pct BETWEEN 0 AND 5) AND retenue_garantie_base IN ('ht', 'ttc'))",
            'ALTER TABLE devis '
                . 'ADD COLUMN retenue_garantie_pct numeric(4,2) NOT NULL DEFAULT 0, '
                . "ADD COLUMN type_marche varchar(10) NOT NULL DEFAULT 'prive'",
            "ALTER TABLE devis ADD CONSTRAINT devis_retenue_garantie_check CHECK (retenue_garantie_pct BETWEEN 0 AND 5 AND type_marche IN ('prive', 'public'))",
            'ALTER TABLE chantiers '
                . "ADD COLUMN retenue_forme varchar(10) NOT NULL DEFAULT 'retenue', "
                . 'ADD COLUMN caution_reference varchar(200) NULL',
            // Une caution a sa référence ; une retenue n'en a pas.
            "ALTER TABLE chantiers ADD CONSTRAINT chantiers_retenue_forme_check CHECK (retenue_forme IN ('retenue', 'caution') AND (retenue_forme = 'caution') = (caution_reference IS NOT NULL))",
            'ALTER TABLE factures '
                . 'ADD COLUMN retenue_pct numeric(4,2) NULL, '
                . 'ADD COLUMN retenue_base varchar(3) NULL, '
                . 'ADD COLUMN retenue_montant numeric(12,2) NOT NULL DEFAULT 0',
            "ALTER TABLE factures ADD CONSTRAINT factures_retenue_check CHECK ((retenue_pct IS NULL OR retenue_pct BETWEEN 0 AND 5) AND (retenue_base IS NULL OR retenue_base IN ('ht', 'ttc')))",
        ] as $instruction) {
            DB::statement($instruction);
        }
    }

    /**
     * @return void
     */
    public function down(): void
    {
        foreach ([
            'ALTER TABLE factures DROP CONSTRAINT IF EXISTS factures_retenue_check',
            'ALTER TABLE factures DROP COLUMN IF EXISTS retenue_pct, DROP COLUMN IF EXISTS retenue_base, DROP COLUMN IF EXISTS retenue_montant',
            'ALTER TABLE chantiers DROP CONSTRAINT IF EXISTS chantiers_retenue_forme_check',
            'ALTER TABLE chantiers DROP COLUMN IF EXISTS retenue_forme, DROP COLUMN IF EXISTS caution_reference',
            'ALTER TABLE devis DROP CONSTRAINT IF EXISTS devis_retenue_garantie_check',
            'ALTER TABLE devis DROP COLUMN IF EXISTS retenue_garantie_pct, DROP COLUMN IF EXISTS type_marche',
            'ALTER TABLE conditions_reglement DROP CONSTRAINT IF EXISTS conditions_reglement_retenue_check',
            'ALTER TABLE conditions_reglement DROP COLUMN IF EXISTS retenue_garantie_pct, DROP COLUMN IF EXISTS retenue_garantie_base',
        ] as $instruction) {
            DB::statement($instruction);
        }
    }
};
