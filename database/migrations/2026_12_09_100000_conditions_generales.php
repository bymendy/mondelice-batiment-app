<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot P3b : conditions générales versionnées (règles du 9 décembre 2026).
 *
 *  - `cgv_versions` : une ligne par version des conditions générales d'une
 *    entreprise ; une version ne change plus jamais ;
 *  - `conditions_reglement` : six valeurs lues par les variables des CGV ;
 *  - `devis` : acompte propre au devis, et choix de joindre ou non les CGV.
 *
 * Le document Devis (§ 10) rangeait les CGV dans `blocs_texte` : elles ont
 * leur table, car ce sont des clauses avec un public, pas un simple texte.
 */
return new class extends Migration
{
    /**
     * @return void
     */
    public function up(): void
    {
        Schema::create('cgv_versions', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id');
            $table->unsignedInteger('version');
            // Liste de clauses : titre (facultatif), texte, public (tous, particulier, professionnel).
            $table->json('clauses');
            $table->unsignedBigInteger('cree_par')->nullable();
            // Validation par un juriste : son nom, la date, et qui l'a notée.
            $table->string('valide_par', 200)->nullable();
            $table->date('valide_le')->nullable();
            $table->unsignedBigInteger('validation_notee_par')->nullable();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->unique(['tenant_id', 'version']);
        });

        Schema::table('conditions_reglement', function (Blueprint $table): void {
            $table->string('indice_revision', 200)->nullable();
            $table->string('delai_paiement_acompte', 200)->nullable();
            $table->decimal('majoration_impaye_pct', 5, 2)->nullable();
            $table->decimal('indemnite_annulation_pct', 5, 2)->nullable();
            $table->string('tribunal_competent', 200)->nullable();
            $table->string('tarif_regie', 200)->nullable();
        });

        Schema::table('devis', function (Blueprint $table): void {
            // Vide : le devis prend l'acompte de l'entreprise. Zéro : pas d'acompte sur ce devis.
            $table->decimal('acompte_pct', 5, 2)->nullable();
            $table->boolean('cgv_jointes')->default(true);
        });
        DB::statement('ALTER TABLE devis ADD CONSTRAINT devis_acompte_pct_check CHECK (acompte_pct IS NULL OR (acompte_pct >= 0 AND acompte_pct <= 100))');
    }

    /**
     * @return void
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE devis DROP CONSTRAINT IF EXISTS devis_acompte_pct_check');
        Schema::table('devis', function (Blueprint $table): void {
            $table->dropColumn(['acompte_pct', 'cgv_jointes']);
        });
        Schema::table('conditions_reglement', function (Blueprint $table): void {
            $table->dropColumn(['indice_revision', 'delai_paiement_acompte', 'majoration_impaye_pct', 'indemnite_annulation_pct', 'tribunal_competent', 'tarif_regie']);
        });
        Schema::dropIfExists('cgv_versions');
    }
};
