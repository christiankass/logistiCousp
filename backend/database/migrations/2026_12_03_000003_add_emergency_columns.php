<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Module Urgences (URG) : date d'ouverture et bilan de clôture d'une
 * opération (rapport de fin d'intervention, RG-51), auteur et date de
 * création d'une expédition. Reportées à la fin des tables dans
 * database/schema.sql. Une demande approuvée dont la réservation est
 * préemptée par une urgence repasse en validation (RG-50).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE sigls.emergency_operations
  ADD COLUMN closing_notes TEXT,
  ADD COLUMN created_at TIMESTAMPTZ NOT NULL DEFAULT now();
ALTER TABLE sigls.shipments
  ADD COLUMN created_by BIGINT REFERENCES sigls.users(id),
  ADD COLUMN created_at TIMESTAMPTZ NOT NULL DEFAULT now();
INSERT INTO sigls.request_transitions VALUES ('APPROUVEE', 'EN_VALIDATION');
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE sigls.emergency_operations DROP COLUMN closing_notes, DROP COLUMN created_at;
ALTER TABLE sigls.shipments DROP COLUMN created_by, DROP COLUMN created_at;
DELETE FROM sigls.request_transitions WHERE from_status = 'APPROUVEE' AND to_status = 'EN_VALIDATION';
SQL);
    }
};
