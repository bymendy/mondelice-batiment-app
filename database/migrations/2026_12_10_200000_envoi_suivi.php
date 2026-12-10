<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 3.7-B1 : envoi suivi du devis (règles du 10 décembre 2026).
 *
 *  - `envois_documents` reçoit le lien personnel du client : empreinte du
 *    jeton (le jeton lui-même n'est jamais enregistré), date de fin, date
 *    d'annulation, adresse du destinataire, date d'envoi de l'e-mail et date
 *    de la première consultation réelle ;
 *  - `document_evenements` : ce qui arrive à un envoi (lien créé, e-mail
 *    envoyé ou en échec, page ouverte, document téléchargé, lien annulé).
 *
 * Données minimisées : l'adresse IP est tronquée, le navigateur est résumé.
 */
return new class extends Migration
{
    /**
     * @return void
     */
    public function up(): void
    {
        Schema::table('envois_documents', function (Blueprint $table): void {
            // Empreinte SHA-256 du jeton du lien. Vide : pas de lien (envoi d'avant ce lot).
            $table->char('jeton_hash', 64)->nullable()->unique();
            $table->timestamp('expire_le')->nullable();
            $table->timestamp('revoque_le')->nullable();
            $table->string('destinataire_email', 255)->nullable();
            $table->timestamp('email_envoye_le')->nullable();
            $table->timestamp('premiere_consultation_le')->nullable();
        });

        Schema::create('document_evenements', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id');
            $table->unsignedBigInteger('envoi_id');
            // lien_cree, email_envoye, email_echec, page_ouverte, telecharge, lien_annule.
            $table->string('type', 30);
            // À la seconde, en UTC.
            $table->timestamp('survenu_le');
            // Visite d'un robot probable : elle ne compte pas comme une consultation.
            $table->boolean('suspect_robot')->default(false);
            $table->string('ip_reduite', 45)->nullable();
            $table->string('agent_resume', 100)->nullable();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('envoi_id')->references('id')->on('envois_documents')->cascadeOnDelete();
            $table->index(['tenant_id', 'envoi_id']);
        });
    }

    /**
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('document_evenements');
        Schema::table('envois_documents', function (Blueprint $table): void {
            $table->dropUnique(['jeton_hash']);
            $table->dropColumn(['jeton_hash', 'expire_le', 'revoque_le', 'destinataire_email', 'email_envoye_le', 'premiere_consultation_le']);
        });
    }
};
