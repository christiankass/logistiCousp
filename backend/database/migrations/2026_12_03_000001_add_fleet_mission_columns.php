<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Module Parc automobile (FLT) : motif de rejet ou d'annulation d'une
 * mission, et motif d'un compteur de départ inférieur au dernier relevé
 * du véhicule (docs/05-algorithmes.md §5.6). Reportées à la fin de la
 * table missions dans database/schema.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE sigls.missions
  ADD COLUMN status_reason TEXT,
  ADD COLUMN odometer_note TEXT;
SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE sigls.missions DROP COLUMN status_reason, DROP COLUMN odometer_note;');
    }
};
