<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sécurité des comptes :
 * - must_change_password : mot de passe à changer à la première connexion
 *   ou après une réinitialisation par un administrateur ;
 * - status_changed_at / status_reason : date et motif du dernier changement
 *   de statut. La suspension automatique après 90 jours d'inactivité (RG-05)
 *   pose le motif INACTIVITE ; une réactivation repart de status_changed_at.
 * Reportées à la fin de la table users dans database/schema.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE sigls.users
  ADD COLUMN must_change_password BOOLEAN NOT NULL DEFAULT FALSE,
  ADD COLUMN status_changed_at TIMESTAMPTZ,
  ADD COLUMN status_reason TEXT CHECK (status_reason IN ('INACTIVITE','ADMINISTRATEUR'));
SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE sigls.users DROP COLUMN must_change_password, DROP COLUMN status_changed_at, DROP COLUMN status_reason;');
    }
};
