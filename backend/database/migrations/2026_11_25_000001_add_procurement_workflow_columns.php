<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Module Approvisionnement (ACH) : colonnes de suivi du circuit de
 * validation des demandes d'achat (RG-04) et des étapes du bon de commande.
 * Reportées à la fin des tables correspondantes dans database/schema.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE sigls.purchase_requests
  ADD COLUMN current_step_id BIGINT REFERENCES sigls.workflow_steps(id),
  ADD COLUMN justification   TEXT,
  ADD COLUMN submitted_at    TIMESTAMPTZ,
  ADD COLUMN approved_at     TIMESTAMPTZ,
  ADD COLUMN cancel_reason   TEXT;

ALTER TABLE sigls.purchase_orders
  ADD COLUMN validated_at  TIMESTAMPTZ,
  ADD COLUMN sent_at       TIMESTAMPTZ,
  ADD COLUMN closed_at     TIMESTAMPTZ,
  ADD COLUMN status_reason TEXT;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE sigls.purchase_requests
  DROP COLUMN current_step_id, DROP COLUMN justification, DROP COLUMN submitted_at,
  DROP COLUMN approved_at, DROP COLUMN cancel_reason;
ALTER TABLE sigls.purchase_orders
  DROP COLUMN validated_at, DROP COLUMN sent_at, DROP COLUMN closed_at, DROP COLUMN status_reason;
SQL);
    }
};
