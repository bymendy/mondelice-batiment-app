<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tâche 3.8, lot C2 : statuts du chantier (règles du 11 décembre 2026).
 *
 *  - `chantiers` reçoit la date du dernier changement de statut et les
 *    données de la réception : avec ou sans réserves, le texte des réserves,
 *    la date de leur levée ;
 *  - `chantier_statuts` : l'historique des passages (de, vers, motif, auteur,
 *    date). Une ligne ne change plus.
 */
return new class extends Migration
{
    /**
     * @return void
     */
    public function up(): void
    {
        Schema::table('chantiers', function (Blueprint $table): void {
            $table->timestamp('statut_change_le')->nullable();
            $table->boolean('reception_avec_reserves')->nullable();
            $table->text('reserves')->nullable();
            $table->date('reserves_levees_le')->nullable();
        });

        Schema::create('chantier_statuts', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id');
            $table->foreignId('chantier_id')->constrained('chantiers')->cascadeOnDelete();
            $table->string('statut_depuis', 30);
            $table->string('statut_vers', 30);
            $table->text('motif')->nullable();
            $table->foreignId('auteur_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('change_le');

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->index(['chantier_id', 'id']);
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('chantier_statuts');
        Schema::table('chantiers', function (Blueprint $table): void {
            $table->dropColumn(['statut_change_le', 'reception_avec_reserves', 'reserves', 'reserves_levees_le']);
        });
    }
};
