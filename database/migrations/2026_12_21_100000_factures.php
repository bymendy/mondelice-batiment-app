<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tâche 3.14, lot A : la table `invoices` de la Phase 1 (en anglais, jamais
 * utilisée, un seul montant par facture) laisse la place à la table
 * `factures` (règles du 21 décembre 2026).
 *
 * Trois types : facture d'acompte, facture de situation, avoir.
 *
 * - une facture en brouillon n'a ni numéro ni date ; elle les reçoit à la
 *   validation, puis elle est figée ;
 * - un numéro n'existe qu'une fois par entreprise ;
 * - une situation ne se facture qu'une fois, un devis n'a qu'une facture
 *   d'acompte, une facture n'a qu'un avoir ;
 * - supprimer un chantier, un devis, un client ou une situation n'efface pas
 *   ses factures : la base le refuse.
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
        $existe = DB::selectOne("SELECT to_regclass('public.invoices') AS nom")->nom !== null;
        if ($existe && (int) DB::table('invoices')->count() > 0) {
            throw new RuntimeException("L'ancienne table invoices contient des lignes : à reprendre à la main avant la migration.");
        }

        foreach ($this->instructions() as $instruction) {
            DB::statement($instruction);
        }
    }

    /**
     * Retour : la nouvelle table est supprimée, l'ancienne table vide est recréée.
     *
     * @return void
     */
    public function down(): void
    {
        foreach ([
            'DROP TABLE IF EXISTS factures',
            'CREATE TABLE invoices ('
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id uuid NULL, '
                . 'construction_site_id bigint NOT NULL CONSTRAINT invoices_construction_site_id_foreign REFERENCES chantiers (id) ON DELETE CASCADE, '
                . 'situation_travaux_id bigint NULL CONSTRAINT invoices_situation_travaux_id_foreign REFERENCES situations_travaux (id) ON DELETE SET NULL, '
                . 'invoice_number varchar(255) NULL, '
                . "type varchar(255) NOT NULL DEFAULT 'acompte', "
                . "status varchar(255) NOT NULL DEFAULT 'a_emettre', "
                . 'amount_ht numeric(10,2) NOT NULL, '
                . 'amount_vat numeric(10,2) NOT NULL, '
                . 'amount_ttc numeric(10,2) NOT NULL, '
                . 'issued_at date NULL, '
                . 'due_at date NULL, '
                . 'paid_at timestamp(0) without time zone NULL, '
                . 'notes text NULL, '
                . 'created_at timestamp(0) without time zone NULL, '
                . 'updated_at timestamp(0) without time zone NULL)',
            'CREATE INDEX invoices_tenant_id_index ON invoices (tenant_id)',
        ] as $instruction) {
            DB::statement($instruction);
        }
    }

    /**
     * @return list<string>
     */
    private function instructions(): array
    {
        $f = 'factures';
        $horodatage = 'timestamp(0) without time zone';
        $montant = 'numeric(12,2) NOT NULL DEFAULT 0';

        return [
            'DROP TABLE IF EXISTS invoices',
            "CREATE TABLE {$f} ("
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id varchar(255) NOT NULL REFERENCES tenants (id) ON DELETE CASCADE, '
                // Sans suppression en cascade : une pièce comptable ne s'efface pas avec ce qu'elle facture.
                . 'chantier_id bigint NOT NULL REFERENCES chantiers (id), '
                . 'devis_id bigint NOT NULL REFERENCES devis (id), '
                . 'client_id bigint NOT NULL REFERENCES clients (id), '
                . 'situation_id bigint NULL REFERENCES situations_travaux (id), '
                // Pour un avoir : la facture qu'il annule.
                . "facture_origine_id bigint NULL REFERENCES {$f} (id), "
                . 'type varchar(20) NOT NULL, '
                . "statut varchar(20) NOT NULL DEFAULT 'brouillon', "
                . 'numero varchar(20) NULL, '
                . 'date_facture date NULL, '
                . 'echeance_le date NULL, '
                // Le pourcentage d'acompte du devis, gardé au moment de la facture.
                . 'acompte_pct numeric(5,2) NULL, '
                // Les travaux de la période, l'acompte déduit, et ce qui reste : le total de la facture.
                . "travaux_ht {$montant}, "
                . "travaux_tva {$montant}, "
                . "travaux_ttc {$montant}, "
                . "acompte_deduit_ht {$montant}, "
                . "acompte_deduit_tva {$montant}, "
                . "acompte_deduit_ttc {$montant}, "
                . "total_ht {$montant}, "
                . "total_tva {$montant}, "
                . "total_ttc {$montant}, "
                . 'detail_tva json NULL, '
                // Copies figées à la validation : le client et l'adresse du chantier.
                . 'client_fige json NULL, '
                . 'adresse_chantier_figee json NULL, '
                . 'motif text NULL, '
                . 'notes text NULL, '
                . 'cree_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . "validee_le {$horodatage} NULL, "
                . 'validee_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . "annulee_le {$horodatage} NULL, "
                . 'annulee_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . "created_at {$horodatage} NULL, "
                . "updated_at {$horodatage} NULL, "
                // Un avoir est émis tout de suite : il n'est jamais en brouillon.
                . "CONSTRAINT {$f}_avoir_check CHECK (type <> 'avoir' OR statut <> 'brouillon'), "
                // Une facture de situation porte sa situation ; un avoir porte la facture qu'il annule.
                . "CONSTRAINT {$f}_liens_check CHECK ((type = 'situation') = (situation_id IS NOT NULL) AND (type = 'avoir') = (facture_origine_id IS NOT NULL)), "
                // Un brouillon n'a ni numéro ni date ; une facture validée a les deux.
                . "CONSTRAINT {$f}_numero_check CHECK ((statut = 'brouillon') = (numero IS NULL) AND (statut = 'brouillon') = (date_facture IS NULL)), "
                . "CONSTRAINT {$f}_statut_check CHECK (statut IN ('brouillon', 'emise', 'payee', 'annulee')), "
                . "CONSTRAINT {$f}_type_check CHECK (type IN ('acompte', 'situation', 'avoir'))"
                . ')',
            "CREATE INDEX {$f}_tenant_id_index ON {$f} (tenant_id)",
            "CREATE INDEX {$f}_chantier_index ON {$f} (tenant_id, chantier_id)",
            // Un numéro n'existe qu'une fois par entreprise.
            "CREATE UNIQUE INDEX {$f}_numero_unique ON {$f} (tenant_id, numero) WHERE numero IS NOT NULL",
            // Une situation ne se facture qu'une fois ; elle redevient facturable si sa facture est annulée.
            "CREATE UNIQUE INDEX {$f}_situation_unique ON {$f} (situation_id) WHERE type = 'situation' AND statut <> 'annulee'",
            // Une seule facture d'acompte par devis.
            "CREATE UNIQUE INDEX {$f}_acompte_unique ON {$f} (devis_id) WHERE type = 'acompte' AND statut <> 'annulee'",
            // Une facture n'a qu'un avoir.
            "CREATE UNIQUE INDEX {$f}_avoir_unique ON {$f} (facture_origine_id) WHERE type = 'avoir'",
        ];
    }
};
