<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tâche 3.7, lot A : automatisations des devis (décisions du 2 décembre 2026).
 *
 *  - `derogations_devis.statut` accepte « expiree » (demande restée sans
 *    réponse, fermée par l'application) ;
 *  - `devis.relance_alerte_niveau` : dernière alerte de relance envoyée
 *    (0 aucune, 1, 2 ou 3), pour ne jamais envoyer deux fois la même ;
 *  - `devis.fin_validite_alertee_le` : date de l'alerte de fin de validité.
 */
return new class extends Migration
{
    /**
     * @return void
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE derogations_devis DROP CONSTRAINT IF EXISTS derogations_devis_statut_check');
        DB::statement("ALTER TABLE derogations_devis ADD CONSTRAINT derogations_devis_statut_check CHECK (statut IN ('en_attente', 'acceptee', 'refusee', 'annulee', 'expiree'))");

        Schema::table('devis', function (Blueprint $table): void {
            $table->unsignedTinyInteger('relance_alerte_niveau')->default(0);
            $table->timestamp('fin_validite_alertee_le')->nullable();
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::table('devis', function (Blueprint $table): void {
            $table->dropColumn(['relance_alerte_niveau', 'fin_validite_alertee_le']);
        });

        DB::statement("UPDATE derogations_devis SET statut = 'annulee' WHERE statut = 'expiree'");
        DB::statement('ALTER TABLE derogations_devis DROP CONSTRAINT IF EXISTS derogations_devis_statut_check');
        DB::statement("ALTER TABLE derogations_devis ADD CONSTRAINT derogations_devis_statut_check CHECK (statut IN ('en_attente', 'acceptee', 'refusee', 'annulee'))");
    }
};
