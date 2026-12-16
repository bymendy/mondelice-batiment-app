<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tâche 3.10, lot A4 : le stock des fournitures (règles du 16 décembre 2026).
 *
 * - `stocks` : l'état du stock, une ligne par fourniture de la Base
 *   (quantité, coût moyen pondéré). La quantité ne passe jamais sous zéro ;
 * - `stock_mouvements` : chaque entrée, sortie vers un chantier, retour d'un
 *   chantier et correction d'inventaire. Un mouvement ne se modifie pas et
 *   ne s'efface pas ;
 * - `reception_commande_lignes` : troisième destination, `hors_stock`, pour
 *   la marchandise d'une commande sans chantier qui ne peut pas entrer en
 *   stock (ligne libre). Seules les fournitures de la Base entrent en stock ;
 * - reprise : les lignes libres déjà reçues « vers le stock » passent à
 *   `hors_stock` ; les fournitures de la Base déjà reçues vers le stock
 *   donnent leurs entrées, dans l'ordre des réceptions.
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
        $rl = 'reception_commande_lignes';
        foreach ([
            'DROP TABLE IF EXISTS stock_mouvements',
            'DROP TABLE IF EXISTS stocks',
            "ALTER TABLE {$rl} DROP CONSTRAINT IF EXISTS {$rl}_valeurs_check",
            "UPDATE {$rl} SET destination = 'stock' WHERE destination = 'hors_stock'",
            "ALTER TABLE {$rl} ADD CONSTRAINT {$rl}_valeurs_check CHECK (quantite > 0 AND montant_ht >= 0 AND destination IN ('chantier', 'stock'))",
        ] as $instruction) {
            DB::statement($instruction);
        }
    }

    /**
     * @return list<string>
     */
    private function instructions(): array
    {
        $s = 'stocks';
        $m = 'stock_mouvements';
        $rl = 'reception_commande_lignes';
        $horodatage = 'timestamp(0) without time zone NULL';

        return [
            "CREATE TABLE {$s} ("
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id varchar(255) NOT NULL REFERENCES tenants (id) ON DELETE CASCADE, '
                . 'fourniture_id bigint NOT NULL REFERENCES fournitures (id), '
                . 'quantite numeric(14,4) NOT NULL DEFAULT 0, '
                . 'cout_moyen_ht numeric(14,6) NOT NULL DEFAULT 0, '
                . "created_at {$horodatage}, "
                . "updated_at {$horodatage}, "
                . "CONSTRAINT {$s}_valeurs_check CHECK (quantite >= 0 AND cout_moyen_ht >= 0), "
                . "CONSTRAINT {$s}_fourniture_unique UNIQUE (tenant_id, fourniture_id)"
                . ')',
            "CREATE TABLE {$m} ("
                . 'id bigserial PRIMARY KEY, '
                . 'tenant_id varchar(255) NOT NULL REFERENCES tenants (id) ON DELETE CASCADE, '
                . 'fourniture_id bigint NOT NULL REFERENCES fournitures (id), '
                . 'type varchar(20) NOT NULL, '
                . "origine varchar(30) NOT NULL DEFAULT 'manuelle', "
                . 'quantite numeric(14,4) NOT NULL, '
                . 'cout_unitaire_ht numeric(14,6) NOT NULL DEFAULT 0, '
                . 'montant_ht numeric(14,2) NOT NULL DEFAULT 0, '
                . 'date_mouvement date NOT NULL, '
                . 'chantier_id bigint NULL REFERENCES chantiers (id), '
                . "reception_commande_ligne_id bigint NULL REFERENCES {$rl} (id), "
                . 'motif text NULL, '
                . 'quantite_apres numeric(14,4) NOT NULL, '
                . 'cout_moyen_apres numeric(14,6) NOT NULL, '
                . 'cree_par bigint NULL REFERENCES users (id) ON DELETE SET NULL, '
                . "created_at {$horodatage}, "
                . "updated_at {$horodatage}, "
                . "CONSTRAINT {$m}_type_check CHECK (type IN ('entree', 'sortie', 'retour', 'correction')), "
                . "CONSTRAINT {$m}_origine_check CHECK (origine IN ('manuelle', 'reception', 'annulation_reception')), "
                . "CONSTRAINT {$m}_valeurs_check CHECK (quantite <> 0 AND cout_unitaire_ht >= 0 AND quantite_apres >= 0 AND cout_moyen_apres >= 0), "
                // Une sortie retire, un retour ajoute, et tous deux nomment un chantier.
                . "CONSTRAINT {$m}_sens_check CHECK ((type <> 'sortie' OR quantite < 0) AND (type <> 'retour' OR quantite > 0)), "
                . "CONSTRAINT {$m}_chantier_check CHECK ((type IN ('sortie', 'retour')) = (chantier_id IS NOT NULL))"
                . ')',
            "CREATE INDEX {$m}_tenant_id_index ON {$m} (tenant_id)",
            "CREATE INDEX {$m}_fourniture_index ON {$m} (fourniture_id, id)",
            "CREATE INDEX {$m}_chantier_index ON {$m} (chantier_id)",
            "CREATE INDEX {$m}_reception_index ON {$m} (reception_commande_ligne_id)",

            // Troisième destination d'une réception.
            "ALTER TABLE {$rl} DROP CONSTRAINT {$rl}_valeurs_check",
            "UPDATE {$rl} SET destination = 'hors_stock' "
                . "WHERE destination = 'stock' AND commande_fournisseur_ligne_id IN (SELECT id FROM commande_fournisseur_lignes WHERE fourniture_id IS NULL)",
            "ALTER TABLE {$rl} ADD CONSTRAINT {$rl}_valeurs_check CHECK (quantite > 0 AND montant_ht >= 0 AND destination IN ('chantier', 'stock', 'hors_stock'))",

            // Reprise : les fournitures de la Base déjà reçues vers le stock (réceptions non annulées), dans l'ordre.
            <<<'SQL'
            DO $reprise$
            DECLARE
                r record;
                q0 numeric;
                c0 numeric;
                q1 numeric;
                c1 numeric;
                prix numeric;
            BEGIN
                FOR r IN
                    SELECT rl.id AS ligne_recue, rl.tenant_id, rl.quantite, rl.montant_ht, l.fourniture_id, l.prix_unitaire_ht, rc.recue_le, rc.cree_par
                    FROM reception_commande_lignes rl
                    JOIN receptions_commande rc ON rc.id = rl.reception_commande_id
                    JOIN commande_fournisseur_lignes l ON l.id = rl.commande_fournisseur_ligne_id
                    WHERE rl.destination = 'stock' AND rc.annulee_le IS NULL AND l.fourniture_id IS NOT NULL
                    ORDER BY rc.recue_le, rl.id
                LOOP
                    SELECT quantite, cout_moyen_ht INTO q0, c0 FROM stocks WHERE tenant_id = r.tenant_id AND fourniture_id = r.fourniture_id;
                    IF NOT FOUND THEN
                        q0 := 0;
                        c0 := 0;
                        INSERT INTO stocks (tenant_id, fourniture_id, quantite, cout_moyen_ht, created_at, updated_at)
                        VALUES (r.tenant_id, r.fourniture_id, 0, 0, now(), now());
                    END IF;
                    prix := r.prix_unitaire_ht;
                    q1 := q0 + r.quantite;
                    c1 := round((q0 * c0 + r.quantite * prix) / q1, 6);
                    UPDATE stocks SET quantite = q1, cout_moyen_ht = c1, updated_at = now() WHERE tenant_id = r.tenant_id AND fourniture_id = r.fourniture_id;
                    INSERT INTO stock_mouvements (tenant_id, fourniture_id, type, origine, quantite, cout_unitaire_ht, montant_ht, date_mouvement,
                        reception_commande_ligne_id, quantite_apres, cout_moyen_apres, cree_par, created_at, updated_at)
                    VALUES (r.tenant_id, r.fourniture_id, 'entree', 'reception', r.quantite, prix, r.montant_ht, r.recue_le,
                        r.ligne_recue, q1, c1, r.cree_par, now(), now());
                END LOOP;
            END
            $reprise$
            SQL,
        ];
    }
};
