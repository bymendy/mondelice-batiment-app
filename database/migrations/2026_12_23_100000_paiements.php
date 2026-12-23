<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tâche 3.14, lot B : les paiements des factures, le litige et les rappels de
 * règlement (règles du 23 décembre 2026).
 *
 * - la table `paiements` : un paiement ne s'efface pas, il s'annule ;
 * - la facture garde le montant réglé, la date où elle a été soldée, le
 *   marqueur « en litige » et le niveau du dernier rappel envoyé ;
 * - une facture est « payée » si, et seulement si, elle a sa date de solde.
 */
return new class extends Migration
{
    /**
     * @return void
     */
    public function up(): void
    {
        $horodatage = 'timestamp(0) without time zone';

        foreach ([
            'CREATE TABLE paiements ('
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id varchar(255) NOT NULL REFERENCES tenants (id) ON DELETE CASCADE, '
                // Sans suppression en cascade : un paiement ne s'efface pas avec sa facture.
                . 'facture_id bigint NOT NULL REFERENCES factures (id), '
                . 'date_paiement date NOT NULL, '
                . 'montant numeric(12,2) NOT NULL, '
                . 'mode varchar(20) NOT NULL, '
                . 'reference varchar(100) NULL, '
                . 'notes text NULL, '
                . "statut varchar(20) NOT NULL DEFAULT 'actif', "
                . 'saisi_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . "annule_le {$horodatage} NULL, "
                . 'annule_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . 'annule_motif text NULL, '
                . "created_at {$horodatage} NULL, "
                . "updated_at {$horodatage} NULL, "
                // Un paiement annulé garde la date de son annulation ; un paiement actif n'en a pas.
                . "CONSTRAINT paiements_annulation_check CHECK ((statut = 'annule') = (annule_le IS NOT NULL)), "
                . "CONSTRAINT paiements_mode_check CHECK (mode IN ('virement', 'cheque', 'carte', 'especes')), "
                . 'CONSTRAINT paiements_montant_check CHECK (montant > 0), '
                . "CONSTRAINT paiements_statut_check CHECK (statut IN ('actif', 'annule'))"
                . ')',
            'CREATE INDEX paiements_tenant_id_index ON paiements (tenant_id)',
            'CREATE INDEX paiements_facture_index ON paiements (tenant_id, facture_id)',
            'ALTER TABLE factures '
                . 'ADD COLUMN montant_regle numeric(12,2) NOT NULL DEFAULT 0, '
                . 'ADD COLUMN payee_le date NULL, '
                . 'ADD COLUMN litige boolean NOT NULL DEFAULT false, '
                . 'ADD COLUMN litige_motif text NULL, '
                . "ADD COLUMN litige_le {$horodatage} NULL, "
                . 'ADD COLUMN litige_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                // Le dernier rappel de règlement envoyé : 0 (aucun) à 4.
                . 'ADD COLUMN rappel_niveau smallint NOT NULL DEFAULT 0, '
                . 'ADD COLUMN rappel_le date NULL',
            // Une facture payée a sa date de solde ; les autres n'en ont pas.
            "ALTER TABLE factures ADD CONSTRAINT factures_payee_check CHECK ((statut = 'payee') = (payee_le IS NOT NULL))",
            'ALTER TABLE factures ADD CONSTRAINT factures_rappel_check CHECK (rappel_niveau BETWEEN 0 AND 4)',
            'ALTER TABLE factures ADD CONSTRAINT factures_regle_check CHECK (montant_regle >= 0)',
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
            'DROP TABLE IF EXISTS paiements',
            'ALTER TABLE factures DROP CONSTRAINT IF EXISTS factures_payee_check',
            'ALTER TABLE factures DROP CONSTRAINT IF EXISTS factures_rappel_check',
            'ALTER TABLE factures DROP CONSTRAINT IF EXISTS factures_regle_check',
            'ALTER TABLE factures DROP COLUMN IF EXISTS montant_regle, DROP COLUMN IF EXISTS payee_le, DROP COLUMN IF EXISTS litige, '
                . 'DROP COLUMN IF EXISTS litige_motif, DROP COLUMN IF EXISTS litige_le, DROP COLUMN IF EXISTS litige_par, '
                . 'DROP COLUMN IF EXISTS rappel_niveau, DROP COLUMN IF EXISTS rappel_le',
        ] as $instruction) {
            DB::statement($instruction);
        }
    }
};
