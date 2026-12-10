<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot P4 : document figé à l'envoi (règles du 10 décembre 2026).
 *
 * `envois_documents` : une ligne par document envoyé. Elle dit quel fichier
 * a été produit (chemin, taille), son empreinte SHA-256, la version des
 * conditions générales jointes, et les avertissements que l'auteur a
 * confirmés. Une ligne ne change plus.
 *
 * La table est volontairement courte. L'envoi suivi (lot 3.7-B) y ajoutera
 * le destinataire, le canal, et les dates « délivré » et « consulté ».
 */
return new class extends Migration
{
    /**
     * @return void
     */
    public function up(): void
    {
        Schema::create('envois_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id');
            $table->unsignedBigInteger('devis_id');
            // devis ou avenant.
            $table->string('type', 20)->default('devis');
            $table->string('chemin', 500);
            $table->string('nom_fichier', 200);
            // Empreinte SHA-256 du fichier, en hexadécimal.
            $table->char('empreinte', 64);
            $table->unsignedInteger('taille');
            // Conditions générales jointes : numéro de version, et validée ou non par un juriste ce jour-là.
            $table->unsignedInteger('cgv_version')->nullable();
            $table->boolean('cgv_validee')->default(false);
            // Avertissements confirmés par l'auteur avant l'envoi : liste de {code, message}.
            $table->json('avertissements')->nullable();
            $table->unsignedBigInteger('envoye_par')->nullable();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('devis_id')->references('id')->on('devis')->cascadeOnDelete();
            $table->foreign('envoye_par')->references('id')->on('users')->nullOnDelete();
            $table->index(['tenant_id', 'devis_id']);
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('envois_documents');
    }
};
