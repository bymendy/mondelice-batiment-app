<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tâche 3.15, lot B : les garanties légales (règles du 24 décembre 2026).
 *
 * Les dates de fin des garanties ne sont pas enregistrées : elles se
 * calculent depuis la date de réception, qui peut être corrigée.
 * La table `chantiers` note seulement pour quelle fin de parfait achèvement
 * l'alerte « réserves non levées » est déjà partie. Si la date de réception
 * est corrigée, la fin change, et l'alerte repart à son heure.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE chantiers ADD COLUMN garantie_alerte_pour date NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE chantiers DROP COLUMN IF EXISTS garantie_alerte_pour');
    }
};
