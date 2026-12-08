<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Module Parc informatique (INF) : fiche technique du matériel
 * informatique (it_assets, qui complète un équipement du patrimoine),
 * licences logicielles et leurs attributions, contrats de garantie et de
 * support. Rôle Responsable informatique (RESP_INFO). Reporté dans
 * database/schema.sql (section 8 bis, audit, RLS, données de référence).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared("SET LOCAL search_path TO sigls, public;\n".<<<'SQL'
-- ---------------------------------------------------------------------
-- 8 bis. Parc informatique (module INF, migration 2026_12_08_000001)
-- ---------------------------------------------------------------------
-- Le matériel informatique (postes, serveurs, réseau, onduleurs…) est un
-- équipement du patrimoine : numéro d'inventaire, QR code, affectation et
-- réforme restent dans assets (module PAT), les pannes dans
-- maintenance_tickets (module MNT) et l'achat dans purchase_orders
-- (module ACH). Le module ajoute la fiche technique, les licences
-- logicielles et les contrats de garantie ou de support.

CREATE TABLE it_assets (
  id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  asset_id          BIGINT NOT NULL UNIQUE REFERENCES assets(id),
  organization_id   BIGINT NOT NULL REFERENCES organizations(id),
  it_type           TEXT NOT NULL CHECK (it_type IN ('POSTE_FIXE','PORTABLE','SERVEUR','STOCKAGE','RESEAU','SECURITE','ONDULEUR','IMPRIMANTE','TELEPHONIE','PERIPHERIQUE','AUTRE')),
  hostname          VARCHAR(100),
  ip_address        INET,
  mac_address       MACADDR,
  operating_system  VARCHAR(100),
  processor         VARCHAR(100),
  ram_gb            NUMERIC(8,1) CHECK (ram_gb > 0),
  storage_gb        NUMERIC(10,1) CHECK (storage_gb > 0),
  rack_location     VARCHAR(100),                                -- salle serveur, baie, position
  criticality       TEXT NOT NULL DEFAULT 'NORMALE' CHECK (criticality IN ('BASSE','NORMALE','HAUTE','CRITIQUE')),
  purchase_order_id BIGINT REFERENCES purchase_orders(id),       -- acquisition (module ACH)
  notes             TEXT,
  created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at        TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX it_assets_hostname_uq ON it_assets(organization_id, lower(hostname)) WHERE hostname IS NOT NULL;
CREATE INDEX it_assets_type_idx ON it_assets(organization_id, it_type);

CREATE TABLE software_licenses (
  id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id   BIGINT NOT NULL REFERENCES organizations(id),
  number            VARCHAR(40) NOT NULL UNIQUE,                 -- LIC-ORG-AAAA-NNNNNN
  name              VARCHAR(200) NOT NULL,
  publisher         VARCHAR(100),
  version           VARCHAR(50),
  license_type      TEXT NOT NULL CHECK (license_type IN ('PERPETUELLE','ABONNEMENT','VOLUME','OEM','LIBRE')),
  license_key       TEXT,                                        -- lu seulement avec it.manage
  seats             INTEGER CHECK (seats > 0),                   -- NULL : postes illimités
  valid_from        DATE,
  valid_to          DATE,                                        -- NULL : sans échéance
  supplier_id       BIGINT REFERENCES suppliers(id),
  purchase_order_id BIGINT REFERENCES purchase_orders(id),
  cost              NUMERIC(16,2) CHECK (cost >= 0),
  currency          CHAR(3) NOT NULL DEFAULT 'USD',
  notes             TEXT,
  is_active         BOOLEAN NOT NULL DEFAULT TRUE,
  created_by        BIGINT NOT NULL REFERENCES users(id),
  created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (valid_to IS NULL OR valid_from IS NULL OR valid_to >= valid_from)
);
CREATE INDEX software_licenses_expiry_idx ON software_licenses(organization_id, valid_to) WHERE is_active;

-- Poste (licence installée sur un équipement) ou utilisateur nommé.
CREATE TABLE license_assignments (
  id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  license_id    BIGINT NOT NULL REFERENCES software_licenses(id),
  asset_id      BIGINT REFERENCES assets(id),
  user_id       BIGINT REFERENCES users(id),
  assigned_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
  assigned_by   BIGINT NOT NULL REFERENCES users(id),
  released_at   TIMESTAMPTZ,
  released_by   BIGINT REFERENCES users(id),
  CHECK ((asset_id IS NULL) <> (user_id IS NULL)),
  CHECK (released_at IS NULL OR released_at >= assigned_at)
);
CREATE UNIQUE INDEX license_assignments_asset_uq ON license_assignments(license_id, asset_id) WHERE released_at IS NULL AND asset_id IS NOT NULL;
CREATE UNIQUE INDEX license_assignments_user_uq ON license_assignments(license_id, user_id) WHERE released_at IS NULL AND user_id IS NOT NULL;

-- Garanties étendues, contrats de support et de maintenance, hébergement,
-- connectivité : les équipements couverts sont dans it_contract_assets.
CREATE TABLE it_contracts (
  id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id   BIGINT NOT NULL REFERENCES organizations(id),
  number            VARCHAR(40) NOT NULL UNIQUE,                 -- CTI-ORG-AAAA-NNNNNN
  title             VARCHAR(200) NOT NULL,
  contract_type     TEXT NOT NULL CHECK (contract_type IN ('GARANTIE','SUPPORT','MAINTENANCE','HEBERGEMENT','CONNECTIVITE','AUTRE')),
  supplier_id       BIGINT REFERENCES suppliers(id),
  supplier_reference VARCHAR(80),
  start_date        DATE NOT NULL,
  end_date          DATE NOT NULL,
  service_level     VARCHAR(200),                                -- ex. intervention sous 4 h ouvrées
  support_contact   VARCHAR(200),
  cost              NUMERIC(16,2) CHECK (cost >= 0),
  currency          CHAR(3) NOT NULL DEFAULT 'USD',
  purchase_order_id BIGINT REFERENCES purchase_orders(id),
  notes             TEXT,
  is_active         BOOLEAN NOT NULL DEFAULT TRUE,
  created_by        BIGINT NOT NULL REFERENCES users(id),
  created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (end_date >= start_date)
);
CREATE INDEX it_contracts_expiry_idx ON it_contracts(organization_id, end_date) WHERE is_active;

CREATE TABLE it_contract_assets (
  contract_id   BIGINT NOT NULL REFERENCES it_contracts(id),
  asset_id      BIGINT NOT NULL REFERENCES assets(id),
  PRIMARY KEY (contract_id, asset_id)
);
CREATE INDEX it_contract_assets_asset_idx ON it_contract_assets(asset_id);

DO $$
DECLARE t TEXT;
BEGIN
  FOREACH t IN ARRAY ARRAY['it_assets','software_licenses','license_assignments','it_contracts','it_contract_assets'] LOOP
    EXECUTE format('CREATE TRIGGER %I_audit AFTER INSERT OR UPDATE OR DELETE ON %I FOR EACH ROW EXECUTE FUNCTION audit_row()', t, t);
  END LOOP;
  FOREACH t IN ARRAY ARRAY['it_assets','software_licenses','it_contracts'] LOOP
    EXECUTE format('CREATE TRIGGER %I_touch BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION touch_updated_at()', t, t);
    EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
    EXECUTE format('CREATE POLICY %I_org_isolation ON %I USING (organization_id = ANY (current_org_ids())) WITH CHECK (organization_id = ANY (current_org_ids()))', t, t);
  END LOOP;
END $$;

INSERT INTO modules (code, name) VALUES ('INF','{"fr":"Parc informatique","en":"IT assets"}') ON CONFLICT (code) DO NOTHING;
INSERT INTO roles (code, name, is_system) VALUES
  ('RESP_INFO','{"fr":"Responsable informatique","en":"IT manager"}',TRUE) ON CONFLICT (code) DO NOTHING;
SQL);
        DB::statement('SET LOCAL search_path TO public, sigls');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE sigls.it_contract_assets, sigls.it_contracts, sigls.license_assignments, sigls.software_licenses, sigls.it_assets;
            DELETE FROM sigls.organization_modules WHERE module_code = 'INF';
            DELETE FROM sigls.modules WHERE code = 'INF';
            DELETE FROM sigls.user_role_scopes WHERE role_id = (SELECT id FROM sigls.roles WHERE code = 'RESP_INFO');
            DELETE FROM sigls.roles WHERE code = 'RESP_INFO';
            SQL);
    }
};
