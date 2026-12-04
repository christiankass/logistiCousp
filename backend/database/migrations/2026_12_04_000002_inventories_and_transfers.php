<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Inventaires (RG-17) et transferts entre entrepôts (RG-16), y compris
// entre l'INSP et le COUSP :
// - le transfert est visible des deux organisations (RLS) ;
// - le coût unitaire suit la ligne pour valoriser l'entrée chez le
//   destinataire, qui ne lit pas les soldes de l'expéditeur ;
// - v_transfer_warehouses liste les entrepôts actifs de toutes les
//   organisations (vue du propriétaire, hors RLS) pour choisir une destination.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE sigls.transfers
              ADD COLUMN validated_by BIGINT REFERENCES sigls.users(id),
              ADD COLUMN shipped_by BIGINT REFERENCES sigls.users(id),
              ADD COLUMN received_by BIGINT REFERENCES sigls.users(id),
              ADD COLUMN notes TEXT,
              ADD COLUMN status_reason TEXT,
              ADD CONSTRAINT transfers_validator_check CHECK (validated_by IS NULL OR validated_by <> created_by);
            ALTER TABLE sigls.transfer_lines ADD COLUMN unit_cost NUMERIC(16,4) CHECK (unit_cost >= 0);
            ALTER TABLE sigls.inventories
              ADD COLUMN notes TEXT,
              ADD COLUMN submitted_at TIMESTAMPTZ,
              ADD COLUMN status_reason TEXT;
            ALTER TABLE sigls.inventory_lines ADD COLUMN unit_cost NUMERIC(16,4) CHECK (unit_cost >= 0);

            DROP POLICY transfers_org_isolation ON sigls.transfers;
            CREATE POLICY transfers_org_isolation ON sigls.transfers
              USING (organization_id = ANY (sigls.current_org_ids()) OR dest_organization_id = ANY (sigls.current_org_ids()))
              WITH CHECK (organization_id = ANY (sigls.current_org_ids()) OR dest_organization_id = ANY (sigls.current_org_ids()));

            CREATE VIEW sigls.v_transfer_warehouses AS
            SELECT w.id, w.code, w.name, w.organization_id, o.code AS organization_code, w.site_id
              FROM sigls.warehouses w
              JOIN sigls.organizations o ON o.id = w.organization_id
              JOIN sigls.sites s ON s.id = w.site_id
             WHERE w.is_active AND s.is_active AND o.is_active;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP VIEW sigls.v_transfer_warehouses;
            DROP POLICY transfers_org_isolation ON sigls.transfers;
            CREATE POLICY transfers_org_isolation ON sigls.transfers
              USING (organization_id = ANY (sigls.current_org_ids())) WITH CHECK (organization_id = ANY (sigls.current_org_ids()));
            ALTER TABLE sigls.inventory_lines DROP COLUMN unit_cost;
            ALTER TABLE sigls.inventories DROP COLUMN notes, DROP COLUMN submitted_at, DROP COLUMN status_reason;
            ALTER TABLE sigls.transfer_lines DROP COLUMN unit_cost;
            ALTER TABLE sigls.transfers DROP CONSTRAINT transfers_validator_check,
              DROP COLUMN validated_by, DROP COLUMN shipped_by, DROP COLUMN received_by, DROP COLUMN notes, DROP COLUMN status_reason;
            SQL);
    }
};
