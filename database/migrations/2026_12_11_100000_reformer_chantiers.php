<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tâche 3.8, lot C1 : la table de la Phase 1 `construction_sites` devient
 * `chantiers`, alignée sur les règles du 11 décembre 2026.
 *
 * - renomme aussi la séquence, les index et la clé étrangère vers le devis ;
 * - tenant_id passe de uuid à texte, avec clé étrangère vers `tenants`
 *   (comme `devis` et `clients`) ;
 * - colonnes renommées : devis_id, numero, statut, debut_prevu_le,
 *   fin_prevue_le, debut_reel_le, fin_reelle_le, receptionne_le, solde_le ;
 * - le devis devient facultatif (un chantier peut exister sans devis) ;
 * - nouvelles colonnes : titre, client, adresse du chantier, affaire,
 *   conducteur responsable, auteur, suppression douce ;
 * - l'ancienne colonne `address` (texte libre) est retirée : l'adresse est
 *   désormais une adresse de chantier du client ;
 * - un seul chantier par devis ; un numéro unique par entreprise ;
 * - les 15 statuts sont contrôlés par la base (14 du cadrage, plus « annulé »).
 *
 * Les lignes existantes sont complétées à partir de leur devis (entreprise,
 * client, adresse, affaire, titre). Les tables qui pointent vers un chantier
 * (situations, factures, commandes, interventions, tickets SAV) gardent leur
 * lien : il suit le renommage de la table. Elles seront reprises dans leurs
 * propres tâches.
 */
return new class extends Migration
{
    private const STATUTS = [
        'cree', 'a_planifier', 'planifie', 'confirme', 'pret_a_demarrer', 'en_cours', 'en_pause', 'bloque',
        'en_attente_validation', 'termine', 'receptionne', 'solde', 'sav', 'clos', 'annule',
    ];

    /**
     * @return void
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE construction_sites RENAME TO chantiers');
        DB::statement('ALTER SEQUENCE IF EXISTS construction_sites_id_seq RENAME TO chantiers_id_seq');
        DB::statement('ALTER INDEX IF EXISTS construction_sites_pkey RENAME TO chantiers_pkey');
        DB::statement('ALTER INDEX IF EXISTS construction_sites_tenant_id_index RENAME TO chantiers_tenant_id_index');
        // La clé vers le devis est recréée plus bas, sans suppression en cascade.
        DB::statement('ALTER TABLE chantiers DROP CONSTRAINT IF EXISTS construction_sites_quote_id_foreign');

        DB::statement('ALTER TABLE chantiers ALTER COLUMN tenant_id TYPE varchar(255) USING tenant_id::text');

        DB::statement('ALTER TABLE chantiers RENAME COLUMN quote_id TO devis_id');
        DB::statement('ALTER TABLE chantiers RENAME COLUMN reference TO numero');
        DB::statement('ALTER TABLE chantiers RENAME COLUMN status TO statut');
        DB::statement('ALTER TABLE chantiers RENAME COLUMN planned_start_at TO debut_prevu_le');
        DB::statement('ALTER TABLE chantiers RENAME COLUMN planned_end_at TO fin_prevue_le');
        DB::statement('ALTER TABLE chantiers RENAME COLUMN actual_start_at TO debut_reel_le');
        DB::statement('ALTER TABLE chantiers RENAME COLUMN actual_end_at TO fin_reelle_le');
        DB::statement('ALTER TABLE chantiers RENAME COLUMN received_at TO receptionne_le');
        DB::statement('ALTER TABLE chantiers RENAME COLUMN settled_at TO solde_le');

        DB::statement('ALTER TABLE chantiers ALTER COLUMN devis_id DROP NOT NULL');
        DB::statement('ALTER TABLE chantiers DROP COLUMN address');

        Schema::table('chantiers', function (Blueprint $table): void {
            $table->string('titre', 200)->nullable();
            $table->foreignId('client_id')->nullable()->constrained('clients');
            $table->foreignId('adresse_chantier_id')->nullable()->constrained('adresses');
            $table->foreignId('opportunite_id')->nullable()->constrained('opportunites')->nullOnDelete();
            $table->foreignId('responsable_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
        });

        // Lignes d'avant ce lot : elles reprennent ce que leur devis sait.
        DB::statement(<<<'SQL'
            UPDATE chantiers c
            SET tenant_id = COALESCE(c.tenant_id, d.tenant_id),
                client_id = d.client_id,
                adresse_chantier_id = d.adresse_chantier_id,
                opportunite_id = d.opportunite_id,
                titre = COALESCE(NULLIF(d.titre, ''), 'Chantier ' || c.id)
            FROM devis d
            WHERE d.id = c.devis_id
        SQL);

        DB::statement('ALTER TABLE chantiers ALTER COLUMN tenant_id SET NOT NULL');
        DB::statement('ALTER TABLE chantiers ALTER COLUMN client_id SET NOT NULL');
        DB::statement('ALTER TABLE chantiers ALTER COLUMN titre SET NOT NULL');

        DB::statement(sprintf(
            "ALTER TABLE chantiers ADD CONSTRAINT chantiers_statut_check CHECK (statut IN ('%s'))",
            implode("', '", self::STATUTS)
        ));
        DB::statement('ALTER TABLE chantiers ADD CONSTRAINT chantiers_dates_prevues_check CHECK (fin_prevue_le IS NULL OR debut_prevu_le IS NULL OR fin_prevue_le >= debut_prevu_le)');
        DB::statement('ALTER TABLE chantiers ADD CONSTRAINT chantiers_dates_reelles_check CHECK (fin_reelle_le IS NULL OR debut_reel_le IS NULL OR fin_reelle_le >= debut_reel_le)');
        DB::statement('CREATE UNIQUE INDEX chantiers_tenant_numero_unique ON chantiers (tenant_id, numero) WHERE numero IS NOT NULL');
        // Un seul chantier par devis ; un chantier supprimé libère son devis.
        DB::statement('CREATE UNIQUE INDEX chantiers_devis_unique ON chantiers (devis_id) WHERE devis_id IS NOT NULL AND deleted_at IS NULL');

        Schema::table('chantiers', function (Blueprint $table): void {
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('devis_id')->references('id')->on('devis');
            $table->index(['tenant_id', 'statut']);
            $table->index(['tenant_id', 'client_id']);
        });
    }

    /**
     * Migration volontairement irréversible : des colonnes et des données
     * n'ont pas d'équivalent dans l'ancienne table.
     *
     * @return void
     *
     * @throws RuntimeException Toujours.
     */
    public function down(): void
    {
        throw new RuntimeException('Migration irréversible : `chantiers` remplace `construction_sites`.');
    }
};
