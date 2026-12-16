<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tâche 3.10, lot A2 : statuts et réceptions des commandes fournisseur
 * (règles du 16 décembre 2026).
 *
 * - `commandes_fournisseur` : date du dernier changement de statut, motif
 *   d'annulation, date et motif du solde du reliquat ;
 * - `commande_fournisseur_lignes` : quantité reçue et quantité abandonnée,
 *   dont la somme ne dépasse jamais la quantité commandée ;
 * - `receptions_commande` : une livraison (date, bon de livraison). Une
 *   réception annulée n'est pas effacée ;
 * - `reception_commande_lignes` : ce qui est reçu, ligne par ligne, avec sa
 *   destination (le chantier de la commande, ou le stock) et son montant au
 *   prix de la commande.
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
        foreach ([
            'DROP TABLE IF EXISTS reception_commande_lignes',
            'DROP TABLE IF EXISTS receptions_commande',
            'ALTER TABLE commande_fournisseur_lignes DROP CONSTRAINT IF EXISTS commande_fournisseur_lignes_recu_check',
            'ALTER TABLE commande_fournisseur_lignes DROP COLUMN IF EXISTS quantite_recue, DROP COLUMN IF EXISTS quantite_abandonnee',
            'ALTER TABLE commandes_fournisseur DROP COLUMN IF EXISTS statut_change_le, DROP COLUMN IF EXISTS annulee_motif, '
                . 'DROP COLUMN IF EXISTS reliquat_solde_le, DROP COLUMN IF EXISTS reliquat_motif',
        ] as $instruction) {
            DB::statement($instruction);
        }
    }

    /**
     * @return list<string>
     */
    private function instructions(): array
    {
        $c = 'commandes_fournisseur';
        $l = 'commande_fournisseur_lignes';
        $r = 'receptions_commande';
        $rl = 'reception_commande_lignes';
        $horodatage = 'timestamp(0) without time zone NULL';

        return [
            "ALTER TABLE {$c} ADD COLUMN statut_change_le {$horodatage}",
            "ALTER TABLE {$c} ADD COLUMN annulee_motif text NULL",
            "ALTER TABLE {$c} ADD COLUMN reliquat_solde_le {$horodatage}",
            "ALTER TABLE {$c} ADD COLUMN reliquat_motif text NULL",
            "ALTER TABLE {$l} ADD COLUMN quantite_recue numeric(12,4) NOT NULL DEFAULT 0",
            "ALTER TABLE {$l} ADD COLUMN quantite_abandonnee numeric(12,4) NOT NULL DEFAULT 0",
            "ALTER TABLE {$l} ADD CONSTRAINT {$l}_recu_check CHECK (quantite_recue >= 0 AND quantite_abandonnee >= 0 AND quantite_recue + quantite_abandonnee <= quantite)",
            "CREATE TABLE {$r} ("
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id varchar(255) NOT NULL REFERENCES tenants (id) ON DELETE CASCADE, '
                . "commande_fournisseur_id bigint NOT NULL REFERENCES {$c} (id) ON DELETE CASCADE, "
                . 'recue_le date NOT NULL, '
                . 'bon_livraison varchar(80) NULL, '
                . 'notes text NULL, '
                . 'cree_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . "annulee_le {$horodatage}, "
                . 'annulee_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . 'annulee_motif text NULL, '
                . "created_at {$horodatage}, "
                . "updated_at {$horodatage}"
                . ')',
            "CREATE INDEX {$r}_tenant_id_index ON {$r} (tenant_id)",
            "CREATE INDEX {$r}_commande_index ON {$r} (commande_fournisseur_id)",
            "CREATE TABLE {$rl} ("
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id varchar(255) NOT NULL REFERENCES tenants (id) ON DELETE CASCADE, '
                . "reception_commande_id bigint NOT NULL REFERENCES {$r} (id) ON DELETE CASCADE, "
                . "commande_fournisseur_ligne_id bigint NOT NULL REFERENCES {$l} (id), "
                . 'quantite numeric(12,4) NOT NULL, '
                . 'destination varchar(20) NOT NULL, '
                . 'montant_ht numeric(12,2) NOT NULL DEFAULT 0, '
                . "created_at {$horodatage}, "
                . "updated_at {$horodatage}, "
                . "CONSTRAINT {$rl}_valeurs_check CHECK (quantite > 0 AND montant_ht >= 0 AND destination IN ('chantier', 'stock')), "
                . "CONSTRAINT {$rl}_unique UNIQUE (reception_commande_id, commande_fournisseur_ligne_id, destination)"
                . ')',
            "CREATE INDEX {$rl}_tenant_id_index ON {$rl} (tenant_id)",
            "CREATE INDEX {$rl}_ligne_index ON {$rl} (commande_fournisseur_ligne_id)",
        ];
    }
};
