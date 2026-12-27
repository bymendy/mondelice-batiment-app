<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tâche 3.14, lot D2 : l'original figé d'une facture (règles du 27 décembre 2026).
 *
 * - la table `factures_documents` : un fichier PDF fabriqué une fois, rangé,
 *   avec son empreinte SHA-256 ;
 * - un seul original par facture ;
 * - la ligne ne s'efface pas avec sa facture : une facture se conserve.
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
            'CREATE TABLE factures_documents ('
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id varchar(255) NOT NULL REFERENCES tenants (id) ON DELETE CASCADE, '
                // Sans suppression en cascade : un original ne s'efface pas avec sa facture.
                . 'facture_id bigint NOT NULL REFERENCES factures (id), '
                . "type varchar(20) NOT NULL DEFAULT 'original', "
                . 'chemin varchar(500) NOT NULL, '
                . 'nom_fichier varchar(200) NOT NULL, '
                // Empreinte SHA-256 du fichier, en hexadécimal.
                . 'empreinte char(64) NOT NULL, '
                . 'taille integer NOT NULL, '
                // Vide : l'original a été figé par l'application (rattrapage automatique).
                . 'fige_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . "created_at {$horodatage} NULL, "
                . "updated_at {$horodatage} NULL, "
                . "CONSTRAINT factures_documents_type_check CHECK (type IN ('original')), "
                . 'CONSTRAINT factures_documents_taille_check CHECK (taille > 0)'
                . ')',
            'CREATE INDEX factures_documents_tenant_id_index ON factures_documents (tenant_id)',
            // Un seul original par facture.
            'CREATE UNIQUE INDEX factures_documents_original_unique ON factures_documents (facture_id, type)',
        ] as $requete) {
            DB::statement($requete);
        }
    }

    /**
     * @return void
     */
    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS factures_documents');
    }
};
