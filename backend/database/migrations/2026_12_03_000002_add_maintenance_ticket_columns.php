<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Module Maintenance (MNT) : motif d'annulation ou de rejet d'une
 * réparation, et auteur de la résolution (séparation des tâches avec la
 * validation, RG-02). Reportées à la fin de la table maintenance_tickets
 * dans database/schema.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE sigls.maintenance_tickets
  ADD COLUMN status_reason TEXT,
  ADD COLUMN resolved_by BIGINT REFERENCES sigls.users(id);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE sigls.maintenance_tickets DROP COLUMN status_reason, DROP COLUMN resolved_by;');
    }
};
