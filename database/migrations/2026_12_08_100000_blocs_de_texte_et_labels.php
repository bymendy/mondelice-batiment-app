<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot P3a : blocs de texte du devis et labels (règles du 8 décembre 2026).
 *
 *  - `blocs_texte` : trois blocs par entreprise (« Nos engagements », mentions
 *    libres, gestion des déchets), vides au départ ;
 *  - `labels` : trois labels au plus par entreprise (nom, numéro, date de fin
 *    de validité, visuel) ;
 *  - `devis` : commentaire au client, affichage des deux blocs facultatifs,
 *    quantité, coût et texte des déchets.
 *
 * La table `devis_blocs` prévue au document Devis (§ 10) n'est pas créée ici :
 * trois blocs fixes tiennent dans des colonnes du devis. Elle viendra avec les
 * CGV versionnées (lot P3b) et le figement à l'envoi (lot P4).
 */
return new class extends Migration
{
    /**
     * @return void
     */
    public function up(): void
    {
        Schema::create('blocs_texte', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id');
            $table->string('type', 30);
            $table->text('contenu')->nullable();
            // Où le bloc est imprimé : au début (sous l'objet) ou à la fin (avant les mentions).
            $table->string('position', 10)->default('fin');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->unique(['tenant_id', 'type']);
        });
        DB::statement("ALTER TABLE blocs_texte ADD CONSTRAINT blocs_texte_type_check CHECK (type IN ('engagements', 'mentions_libres', 'dechets'))");
        DB::statement("ALTER TABLE blocs_texte ADD CONSTRAINT blocs_texte_position_check CHECK (position IN ('debut', 'fin'))");

        Schema::create('labels', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id');
            $table->string('nom', 100);
            $table->string('numero', 100)->nullable();
            $table->date('date_fin')->nullable();
            // Extension du visuel rangé (png ou jpg) ; vide s'il n'y en a pas.
            $table->string('visuel', 10)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->index('tenant_id');
        });

        Schema::table('devis', function (Blueprint $table): void {
            $table->text('commentaire_client')->nullable();
            $table->boolean('engagements_visible')->default(true);
            $table->boolean('mentions_libres_visible')->default(true);
            $table->decimal('dechets_quantite', 10, 2)->nullable();
            $table->string('dechets_unite', 10)->nullable();
            $table->decimal('dechets_cout_ht', 10, 2)->nullable();
            // Vide : le devis imprime le texte de l'entreprise.
            $table->text('dechets_texte')->nullable();
        });
        DB::statement("ALTER TABLE devis ADD CONSTRAINT devis_dechets_unite_check CHECK (dechets_unite IS NULL OR dechets_unite IN ('m3', 'tonne', 'kg'))");
    }

    /**
     * @return void
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE devis DROP CONSTRAINT IF EXISTS devis_dechets_unite_check');
        Schema::table('devis', function (Blueprint $table): void {
            $table->dropColumn(['commentaire_client', 'engagements_visible', 'mentions_libres_visible', 'dechets_quantite', 'dechets_unite', 'dechets_cout_ht', 'dechets_texte']);
        });
        Schema::dropIfExists('labels');
        Schema::dropIfExists('blocs_texte');
    }
};
