<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Socle du schéma métier SIGLS (schéma PostgreSQL « sigls »).
 *
 * Charge une copie figée de database/schema.sql telle qu'elle était au
 * démarrage de la phase 1. Les évolutions suivantes se font par des
 * migrations incrémentales, reportées aussi dans database/schema.sql :
 * la CI vérifie que les deux restent identiques (scripts/check-schema-parity.sh).
 */
return new class extends Migration
{
    /** Le fichier SQL gère lui-même sa transaction (BEGIN … COMMIT). */
    public $withinTransaction = false;

    public function up(): void
    {
        // migrate:fresh supprime les tables mais pas les fonctions ni les
        // extensions : on retire un schéma « sigls » resté vide. S'il contient
        // encore des tables, on s'arrête plutôt que de risquer des données.
        $tables = DB::selectOne("SELECT count(*) AS n FROM pg_tables WHERE schemaname = 'sigls'")->n;
        if ($tables > 0) {
            throw new RuntimeException('Le schéma sigls contient déjà des tables : migration de base refusée. / Schema sigls already has tables: baseline migration refused.');
        }
        DB::statement('DROP SCHEMA IF EXISTS sigls CASCADE');

        DB::unprepared(file_get_contents(database_path('sql/0001_sigls_baseline.sql')));

        // Le fichier SQL positionne search_path = sigls, public : on rétablit
        // celui de la connexion pour que les migrations suivantes créent les
        // tables du framework dans public.
        DB::statement('SET search_path TO public, sigls');
    }

    public function down(): void
    {
        DB::statement('DROP SCHEMA IF EXISTS sigls CASCADE');
    }
};
