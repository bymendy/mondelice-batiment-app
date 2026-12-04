<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot P1 : profil de l'entreprise (décisions du 4 décembre 2026).
 *
 *  - `entreprises` : coordonnées et mentions légales, une ligne par entreprise ;
 *    pays, monnaie, fuseau horaire et langue des documents (France, euro,
 *    Europe/Paris et français par défaut) ;
 *  - `assurances` : décennale, responsabilité civile ;
 *  - `conditions_reglement` : une ligne par entreprise.
 *
 * Ces informations alimenteront les mentions du devis en PDF (lot P2).
 */
return new class extends Migration
{
    /**
     * @return void
     */
    public function up(): void
    {
        Schema::create('entreprises', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id');
            $table->string('raison_sociale', 200)->nullable();
            $table->string('forme_juridique', 80)->nullable();
            $table->decimal('capital', 14, 2)->nullable();
            $table->string('adresse', 255)->nullable();
            $table->string('code_postal', 20)->nullable();
            $table->string('ville', 120)->nullable();
            $table->char('pays', 2)->default('FR');
            $table->string('telephone', 40)->nullable();
            $table->string('telephone_2', 40)->nullable();
            $table->string('email', 255)->nullable();
            $table->string('site_web', 255)->nullable();
            // Identifiant légal de l'entreprise : le SIRET en France.
            $table->string('identifiant', 40)->nullable();
            $table->string('registre', 120)->nullable();
            $table->string('code_ape', 10)->nullable();
            $table->string('tva_intracom', 30)->nullable();
            $table->string('regime_tva', 20)->default('normal');
            $table->char('monnaie', 3)->default('EUR');
            $table->string('fuseau', 64)->default('Europe/Paris');
            $table->string('langue', 5)->default('fr');
            $table->string('mediateur_nom', 200)->nullable();
            $table->string('mediateur_site', 255)->nullable();
            $table->string('mediateur_adresse', 255)->nullable();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->unique('tenant_id');
        });
        DB::statement("ALTER TABLE entreprises ADD CONSTRAINT entreprises_regime_tva_check CHECK (regime_tva IN ('normal', 'franchise', 'autoliquidation', 'association'))");

        Schema::create('assurances', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id');
            $table->string('type', 30);
            $table->string('assureur', 200);
            $table->string('numero_contrat', 80);
            $table->text('activites')->nullable();
            $table->string('zone', 255)->nullable();
            $table->date('date_fin')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->index(['tenant_id', 'type']);
        });
        DB::statement("ALTER TABLE assurances ADD CONSTRAINT assurances_type_check CHECK (type IN ('decennale', 'responsabilite_civile'))");

        Schema::create('conditions_reglement', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id');
            $table->json('modes')->nullable();
            $table->string('iban', 34)->nullable();
            $table->string('bic', 11)->nullable();
            $table->string('ordre_cheque', 200)->nullable();
            $table->unsignedSmallInteger('delai_jours')->nullable();
            $table->string('type_delai', 20)->default('net');
            $table->decimal('taux_penalites', 5, 2)->nullable();
            $table->decimal('indemnite_recouvrement', 8, 2)->nullable();
            $table->string('mention_escompte', 255)->nullable();
            $table->decimal('acompte_pct', 5, 2)->nullable();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->unique('tenant_id');
        });
        DB::statement("ALTER TABLE conditions_reglement ADD CONSTRAINT conditions_reglement_type_delai_check CHECK (type_delai IN ('net', 'fin_de_mois'))");
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('conditions_reglement');
        Schema::dropIfExists('assurances');
        Schema::dropIfExists('entreprises');
    }
};
