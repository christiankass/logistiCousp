-- =====================================================================
-- SIGLS – Système Intégré de Gestion Logistique Sanitaire
-- Schéma PostgreSQL 16 de référence (phases 1 à 3)
--
-- Conventions
--   * Clés primaires BIGINT GENERATED ALWAYS AS IDENTITY.
--   * Horodatages en TIMESTAMPTZ (UTC en base, affichage Africa/Kinshasa
--     ou Africa/Lubumbashi selon le site).
--   * Quantités NUMERIC(14,3), montants NUMERIC(16,2), devise explicite.
--   * Énumérations : TEXT + CHECK (plus simple à faire évoluer avec les
--     migrations Laravel qu'un type ENUM PostgreSQL).
--   * Bilinguisme français / anglais obligatoire : les libellés de référentiel
--     (modules, rôles, unités, catégories, produits) sont en JSONB
--     {"fr": "...", "en": "..."} avec les deux langues exigées par CHECK ;
--     les statuts et motifs sont des codes traduits par l'interface.
--   * Chaque table métier porte organization_id (cloisonnement INSP / COUSP
--     et Row Level Security).
--   * Les mouvements de stock sont immuables (trigger) ; les soldes sont
--     maintenus par trigger à partir des mouvements et des réservations,
--     ce qui rend impossible un solde négatif ou une sur-réservation.
-- =====================================================================

BEGIN;

CREATE SCHEMA IF NOT EXISTS sigls;
SET search_path = sigls, public;

CREATE EXTENSION IF NOT EXISTS btree_gist;   -- contraintes d'exclusion (missions)
CREATE EXTENSION IF NOT EXISTS pg_trgm;      -- recherche plein texte approximative
CREATE EXTENSION IF NOT EXISTS citext;       -- e-mails insensibles à la casse

-- ---------------------------------------------------------------------
-- 0. Utilitaires
-- ---------------------------------------------------------------------

-- Utilisateur applicatif courant, positionné par l'API à chaque requête :
--   SET LOCAL app.user_id = '42'; SET LOCAL app.org_ids = '1,2';
CREATE FUNCTION current_app_user() RETURNS BIGINT
LANGUAGE sql STABLE AS $$
  SELECT NULLIF(current_setting('app.user_id', true), '')::BIGINT
$$;

CREATE FUNCTION current_org_ids() RETURNS BIGINT[]
LANGUAGE sql STABLE AS $$
  SELECT COALESCE(string_to_array(NULLIF(current_setting('app.org_ids', true), ''), ',')::BIGINT[], '{}')
$$;

-- Libellé dans la langue demandée, repli sur le français.
CREATE FUNCTION label(p_name JSONB, p_locale TEXT DEFAULT 'fr') RETURNS TEXT
LANGUAGE sql IMMUTABLE AS $$
  SELECT COALESCE(p_name->>p_locale, p_name->>'fr')
$$;

CREATE FUNCTION touch_updated_at() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  NEW.updated_at := now();
  RETURN NEW;
END $$;

CREATE FUNCTION forbid_update_delete() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  RAISE EXCEPTION 'Table % immuable : % interdit. Utiliser une opération corrective.',
    TG_TABLE_NAME, TG_OP USING ERRCODE = 'P0001';
END $$;

-- ---------------------------------------------------------------------
-- 1. Référentiel organisationnel
-- ---------------------------------------------------------------------

CREATE TABLE organizations (
  id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  code         VARCHAR(20)  NOT NULL UNIQUE,            -- INSP, COUSP
  name         VARCHAR(200) NOT NULL,
  org_type     TEXT NOT NULL CHECK (org_type IN ('INSP','COUSP','AUTRE')),
  parent_id    BIGINT REFERENCES organizations(id),
  is_active    BOOLEAN NOT NULL DEFAULT TRUE,
  default_locale TEXT NOT NULL DEFAULT 'fr' CHECK (default_locale IN ('fr','en')),
  settings     JSONB NOT NULL DEFAULT '{}'::jsonb,      -- délais, seuils par défaut
  created_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at   TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE modules (
  code         VARCHAR(10) PRIMARY KEY,                 -- SOC, REF, STK, DEM, ACH, PAT, FLT, MNT, URG, BI, INF
  name         JSONB NOT NULL CHECK (name ? 'fr' AND name ? 'en' AND length(name->>'fr') > 0 AND length(name->>'en') > 0)
);

CREATE TABLE organization_modules (
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  module_code     VARCHAR(10) NOT NULL REFERENCES modules(code),
  enabled         BOOLEAN NOT NULL DEFAULT TRUE,
  enabled_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (organization_id, module_code)
);

CREATE TABLE provinces (
  id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  code         VARCHAR(10)  NOT NULL UNIQUE,            -- ex. KN (Kinshasa), NK (Nord-Kivu)
  name         VARCHAR(100) NOT NULL UNIQUE
);

CREATE TABLE sites (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  province_id     BIGINT NOT NULL REFERENCES provinces(id),
  code            VARCHAR(20)  NOT NULL,
  name            VARCHAR(200) NOT NULL,
  site_type       TEXT NOT NULL CHECK (site_type IN ('SIEGE','ANTENNE','LABORATOIRE','ENTREPOT','AUTRE')),
  address         TEXT,
  latitude        NUMERIC(9,6),
  longitude       NUMERIC(9,6),
  timezone        TEXT NOT NULL DEFAULT 'Africa/Kinshasa',
  is_active       BOOLEAN NOT NULL DEFAULT TRUE,
  created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (organization_id, code)
);
CREATE INDEX sites_province_idx ON sites(province_id);

CREATE TABLE departments (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  site_id         BIGINT REFERENCES sites(id),
  parent_id       BIGINT REFERENCES departments(id),
  code            VARCHAR(20)  NOT NULL,
  name            VARCHAR(200) NOT NULL,
  is_active       BOOLEAN NOT NULL DEFAULT TRUE,
  created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (organization_id, code)
);

CREATE TABLE warehouses (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  site_id         BIGINT NOT NULL REFERENCES sites(id),
  code            VARCHAR(20)  NOT NULL,
  name            VARCHAR(200) NOT NULL,
  warehouse_type  TEXT NOT NULL CHECK (warehouse_type IN ('CENTRAL','PROVINCIAL','SITE','TRANSIT','QUARANTAINE')),
  is_cold_chain   BOOLEAN NOT NULL DEFAULT FALSE,
  is_frozen       BOOLEAN NOT NULL DEFAULT FALSE,       -- gel des sorties pendant un inventaire (RG-17)
  is_active       BOOLEAN NOT NULL DEFAULT TRUE,
  created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (organization_id, code)
);
CREATE INDEX warehouses_site_idx ON warehouses(site_id);

-- ---------------------------------------------------------------------
-- 2. Identité, rôles, périmètres
-- ---------------------------------------------------------------------

CREATE TABLE users (
  id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id   BIGINT NOT NULL REFERENCES organizations(id),  -- organisation de rattachement
  department_id     BIGINT REFERENCES departments(id),
  matricule         VARCHAR(50),
  full_name         VARCHAR(200) NOT NULL,
  email             CITEXT NOT NULL UNIQUE,
  phone             VARCHAR(30),
  preferred_locale  TEXT NOT NULL DEFAULT 'fr' CHECK (preferred_locale IN ('fr','en')),
  password_hash     TEXT NOT NULL,                     -- argon2id
  totp_secret_enc   TEXT,                              -- chiffré applicativement
  status            TEXT NOT NULL DEFAULT 'ACTIF' CHECK (status IN ('ACTIF','SUSPENDU','DESACTIVE')),
  last_login_at     TIMESTAMPTZ,
  password_changed_at TIMESTAMPTZ,
  created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  must_change_password BOOLEAN NOT NULL DEFAULT FALSE,  -- 1re connexion ou réinitialisation par un administrateur
  status_changed_at TIMESTAMPTZ,                        -- dernier changement de statut (réactivation incluse)
  status_reason     TEXT CHECK (status_reason IN ('INACTIVITE','ADMINISTRATEUR'))  -- INACTIVITE : suspension automatique (RG-05)
);

CREATE TABLE roles (
  id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  code        VARCHAR(50)  NOT NULL UNIQUE,            -- ADMIN, DG, COORD_COUSP, RESP_LOG, GEST_STOCK ...
  name        JSONB NOT NULL CHECK (name ? 'fr' AND name ? 'en' AND length(name->>'fr') > 0 AND length(name->>'en') > 0),
  is_system   BOOLEAN NOT NULL DEFAULT FALSE
);

CREATE TABLE permissions (
  id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  code        VARCHAR(100) NOT NULL UNIQUE,            -- stock.movement.create, request.approve ...
  module_code VARCHAR(10) NOT NULL REFERENCES modules(code),
  description JSONB                                    -- {"fr": "...", "en": "..."}
);

CREATE TABLE role_permissions (
  role_id       BIGINT NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
  permission_id BIGINT NOT NULL REFERENCES permissions(id) ON DELETE CASCADE,
  PRIMARY KEY (role_id, permission_id)
);

-- Un utilisateur reçoit un rôle sur un périmètre (RG-01).
CREATE TABLE user_role_scopes (
  id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  user_id       BIGINT NOT NULL REFERENCES users(id),
  role_id       BIGINT NOT NULL REFERENCES roles(id),
  scope_type    TEXT NOT NULL CHECK (scope_type IN ('PLATEFORME','ORGANISATION','PROVINCE','SITE','ENTREPOT','DIRECTION')),
  scope_id      BIGINT,                                 -- NULL pour PLATEFORME
  valid_from    DATE NOT NULL DEFAULT CURRENT_DATE,
  valid_to      DATE,
  granted_by    BIGINT REFERENCES users(id),
  created_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK ((scope_type = 'PLATEFORME') = (scope_id IS NULL)),
  CHECK (valid_to IS NULL OR valid_to >= valid_from),
  UNIQUE (user_id, role_id, scope_type, scope_id)
);
CREATE INDEX user_role_scopes_user_idx ON user_role_scopes(user_id);

CREATE TABLE login_history (
  id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  user_id     BIGINT REFERENCES users(id),
  email_tried CITEXT,
  success     BOOLEAN NOT NULL,
  ip_address  INET,
  user_agent  TEXT,
  failure_reason TEXT,
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX login_history_user_idx ON login_history(user_id, created_at DESC);

-- ---------------------------------------------------------------------
-- 3. Workflow de validation paramétrable (RG-04)
-- ---------------------------------------------------------------------

CREATE TABLE workflow_definitions (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  document_type   TEXT NOT NULL CHECK (document_type IN ('DEMANDE_LOGISTIQUE','DEMANDE_ACHAT','BON_COMMANDE','AJUSTEMENT_STOCK','TRANSFERT','REFORME','MISSION')),
  name            VARCHAR(200) NOT NULL,
  min_amount      NUMERIC(16,2) NOT NULL DEFAULT 0,
  max_amount      NUMERIC(16,2),
  is_emergency    BOOLEAN NOT NULL DEFAULT FALSE,       -- circuit court COUSP (RG-50)
  is_active       BOOLEAN NOT NULL DEFAULT TRUE,
  CHECK (max_amount IS NULL OR max_amount > min_amount)
);

CREATE TABLE workflow_steps (
  id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  workflow_id       BIGINT NOT NULL REFERENCES workflow_definitions(id) ON DELETE CASCADE,
  step_order        SMALLINT NOT NULL CHECK (step_order > 0),
  name              VARCHAR(100) NOT NULL,
  approver_role_id  BIGINT NOT NULL REFERENCES roles(id),
  scope_resolution  TEXT NOT NULL CHECK (scope_resolution IN ('DIRECTION_DEMANDEUR','SITE_DEMANDEUR','PROVINCE_DEMANDEUR','ENTREPOT_SOURCE','ORGANISATION')),
  sla_hours         INTEGER CHECK (sla_hours > 0),
  UNIQUE (workflow_id, step_order)
);

CREATE TABLE approvals (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  document_type   TEXT NOT NULL,
  document_id     BIGINT NOT NULL,
  workflow_step_id BIGINT NOT NULL REFERENCES workflow_steps(id),
  decision        TEXT NOT NULL CHECK (decision IN ('APPROUVE','REJETE','RENVOYE')),
  decided_by      BIGINT NOT NULL REFERENCES users(id),
  comment         TEXT,
  decided_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (decision = 'APPROUVE' OR comment IS NOT NULL)  -- rejet ou renvoi motivé
);
CREATE INDEX approvals_doc_idx ON approvals(document_type, document_id);

-- ---------------------------------------------------------------------
-- 4. Catalogue produits
-- ---------------------------------------------------------------------

CREATE TABLE units (
  code        VARCHAR(20) PRIMARY KEY,                  -- BTE, CRT, PCE, L, KG ...
  name        JSONB NOT NULL CHECK (name ? 'fr' AND name ? 'en' AND length(name->>'fr') > 0 AND length(name->>'en') > 0)
);

CREATE TABLE categories (
  id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  parent_id   BIGINT REFERENCES categories(id),
  code        VARCHAR(30)  NOT NULL UNIQUE,
  name        JSONB NOT NULL CHECK (name ? 'fr' AND name ? 'en' AND length(name->>'fr') > 0 AND length(name->>'en') > 0),
  kind        TEXT NOT NULL CHECK (kind IN ('CONSOMMABLE','MEDICAMENT','EPI','EQUIPEMENT','VEHICULE','CARBURANT','FOURNITURE','AUTRE'))
);

CREATE TABLE products (
  id                   BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  code                 VARCHAR(50)  NOT NULL UNIQUE,
  name                 JSONB NOT NULL CHECK (name ? 'fr' AND name ? 'en' AND length(name->>'fr') > 0 AND length(name->>'en') > 0),
  category_id          BIGINT NOT NULL REFERENCES categories(id),
  unit_code            VARCHAR(20)  NOT NULL REFERENCES units(code),
  is_perishable        BOOLEAN NOT NULL DEFAULT FALSE,
  is_lot_tracked       BOOLEAN NOT NULL DEFAULT FALSE,
  is_serialized        BOOLEAN NOT NULL DEFAULT FALSE,  -- bien durable suivi comme asset
  requires_cold_chain  BOOLEAN NOT NULL DEFAULT FALSE,
  requires_qc          BOOLEAN NOT NULL DEFAULT FALSE,  -- lot en quarantaine à la réception
  min_shelf_life_days  INTEGER NOT NULL DEFAULT 0 CHECK (min_shelf_life_days >= 0),
  reference_price      NUMERIC(16,2) CHECK (reference_price >= 0),
  currency             CHAR(3) NOT NULL DEFAULT 'USD',
  is_active            BOOLEAN NOT NULL DEFAULT TRUE,
  created_at           TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at           TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (NOT is_perishable OR is_lot_tracked)          -- RG-12
);
CREATE INDEX products_category_idx ON products(category_id);
CREATE INDEX products_name_fr_trgm ON products USING gin ((name->>'fr') gin_trgm_ops);
CREATE INDEX products_name_en_trgm ON products USING gin ((name->>'en') gin_trgm_ops);

CREATE TABLE product_barcodes (
  barcode     VARCHAR(64) PRIMARY KEY,                  -- GTIN, code interne
  product_id  BIGINT NOT NULL REFERENCES products(id),
  pack_qty    NUMERIC(14,3) NOT NULL DEFAULT 1 CHECK (pack_qty > 0)
);

-- Seuils par produit et entrepôt (RG-18)
CREATE TABLE stock_thresholds (
  warehouse_id  BIGINT NOT NULL REFERENCES warehouses(id),
  product_id    BIGINT NOT NULL REFERENCES products(id),
  min_qty       NUMERIC(14,3) NOT NULL DEFAULT 0 CHECK (min_qty >= 0),
  max_qty       NUMERIC(14,3),
  expiry_alert_days INTEGER NOT NULL DEFAULT 90 CHECK (expiry_alert_days >= 0),
  PRIMARY KEY (warehouse_id, product_id),
  CHECK (max_qty IS NULL OR max_qty >= min_qty)
);

-- ---------------------------------------------------------------------
-- 5. Stocks : lots, soldes, mouvements, réservations
-- ---------------------------------------------------------------------

-- Un produit non suivi par lot possède un lot technique unique
-- (lot_number = 'SANS-LOT', expiry_date NULL) : le solde est toujours tenu
-- par (entrepôt, lot), ce qui unifie FEFO et non-FEFO.
CREATE TABLE stock_lots (
  id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  product_id    BIGINT NOT NULL REFERENCES products(id),
  lot_number    VARCHAR(80) NOT NULL,
  expiry_date   DATE,
  manufacture_date DATE,
  manufacturer  VARCHAR(200),
  supplier_id   BIGINT,                                 -- FK ajoutée après suppliers
  unit_cost     NUMERIC(16,4) CHECK (unit_cost >= 0),
  currency      CHAR(3) NOT NULL DEFAULT 'USD',
  status        TEXT NOT NULL DEFAULT 'LIBERE' CHECK (status IN ('QUARANTAINE','LIBERE','BLOQUE','EXPIRE','REJETE','DETRUIT','EPUISE')),
  blocked_reason TEXT,
  created_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (product_id, lot_number),
  CHECK (manufacture_date IS NULL OR expiry_date IS NULL OR expiry_date > manufacture_date),
  CHECK (status <> 'BLOQUE' OR blocked_reason IS NOT NULL)
);
CREATE INDEX stock_lots_expiry_idx ON stock_lots(expiry_date) WHERE status = 'LIBERE';

CREATE TABLE stock_balances (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  warehouse_id    BIGINT NOT NULL REFERENCES warehouses(id),
  product_id      BIGINT NOT NULL REFERENCES products(id),
  lot_id          BIGINT NOT NULL REFERENCES stock_lots(id),
  qty_physical    NUMERIC(14,3) NOT NULL DEFAULT 0,
  qty_reserved    NUMERIC(14,3) NOT NULL DEFAULT 0,
  qty_blocked     NUMERIC(14,3) NOT NULL DEFAULT 0,     -- endommagé, en attente de décision
  avg_unit_cost   NUMERIC(16,4) NOT NULL DEFAULT 0,
  version         BIGINT NOT NULL DEFAULT 0,            -- verrou optimiste / curseur de sync
  updated_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (warehouse_id, lot_id),
  CONSTRAINT balance_physical_non_negative CHECK (qty_physical >= 0),              -- RG-14
  CONSTRAINT balance_reserved_non_negative CHECK (qty_reserved >= 0),
  CONSTRAINT balance_blocked_non_negative  CHECK (qty_blocked >= 0),
  CONSTRAINT balance_no_over_commit CHECK (qty_reserved + qty_blocked <= qty_physical)  -- RG-10
);
CREATE INDEX stock_balances_product_wh_idx ON stock_balances(product_id, warehouse_id);
CREATE INDEX stock_balances_org_idx ON stock_balances(organization_id);

CREATE TABLE stock_movements (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  warehouse_id    BIGINT NOT NULL REFERENCES warehouses(id),
  product_id      BIGINT NOT NULL REFERENCES products(id),
  lot_id          BIGINT NOT NULL REFERENCES stock_lots(id),
  movement_type   TEXT NOT NULL CHECK (movement_type IN (
                    'RECEPTION','SORTIE_DEMANDE','SORTIE_URGENCE','TRANSFERT_SORTIE','TRANSFERT_ENTREE',
                    'AJUSTEMENT_POSITIF','AJUSTEMENT_NEGATIF','PERTE','DESTRUCTION','RETOUR',
                    'STOCK_INITIAL','ANNULATION')),
  direction       SMALLINT NOT NULL CHECK (direction IN (1, -1)),   -- +1 entrée, -1 sortie
  quantity        NUMERIC(14,3) NOT NULL CHECK (quantity > 0),
  unit_cost       NUMERIC(16,4) CHECK (unit_cost >= 0),
  source_type     TEXT,                                -- REQUEST_ITEM, DELIVERY_ITEM, TRANSFER_LINE, INVENTORY_LINE ...
  source_id       BIGINT,
  reversal_of_id  BIGINT UNIQUE REFERENCES stock_movements(id),     -- RG-11 : une seule annulation par mouvement
  reason          TEXT,
  performed_by    BIGINT NOT NULL REFERENCES users(id),
  client_op_id    UUID UNIQUE,                         -- idempotence de la synchronisation hors ligne
  occurred_at     TIMESTAMPTZ NOT NULL DEFAULT now(),  -- date métier (peut précéder la sync)
  recorded_at     TIMESTAMPTZ NOT NULL DEFAULT now(),  -- date d'enregistrement serveur
  CHECK ((movement_type = 'ANNULATION') = (reversal_of_id IS NOT NULL)),
  CHECK (movement_type NOT IN ('AJUSTEMENT_POSITIF','AJUSTEMENT_NEGATIF','PERTE','DESTRUCTION','ANNULATION') OR reason IS NOT NULL),
  CHECK (
    (movement_type IN ('RECEPTION','TRANSFERT_ENTREE','AJUSTEMENT_POSITIF','RETOUR','STOCK_INITIAL') AND direction = 1) OR
    (movement_type IN ('SORTIE_DEMANDE','SORTIE_URGENCE','TRANSFERT_SORTIE','AJUSTEMENT_NEGATIF','PERTE','DESTRUCTION') AND direction = -1) OR
    (movement_type = 'ANNULATION')
  )
);
CREATE INDEX stock_movements_wh_product_idx ON stock_movements(warehouse_id, product_id, occurred_at DESC);
CREATE INDEX stock_movements_lot_idx ON stock_movements(lot_id);
CREATE INDEX stock_movements_source_idx ON stock_movements(source_type, source_id);
CREATE INDEX stock_movements_org_date_idx ON stock_movements(organization_id, occurred_at DESC);

CREATE TRIGGER stock_movements_immutable
  BEFORE UPDATE OR DELETE ON stock_movements
  FOR EACH ROW EXECUTE FUNCTION forbid_update_delete();

-- Contrôles et application d'un mouvement sur le solde.
CREATE FUNCTION apply_stock_movement() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
  v_lot        stock_lots%ROWTYPE;
  v_wh         warehouses%ROWTYPE;
  v_orig       stock_movements%ROWTYPE;
  v_bal        stock_balances%ROWTYPE;
BEGIN
  SELECT * INTO v_lot FROM stock_lots WHERE id = NEW.lot_id;
  IF v_lot.product_id <> NEW.product_id THEN
    RAISE EXCEPTION 'Le lot % n''appartient pas au produit %', NEW.lot_id, NEW.product_id;
  END IF;

  SELECT * INTO v_wh FROM warehouses WHERE id = NEW.warehouse_id;
  IF v_wh.organization_id <> NEW.organization_id THEN
    RAISE EXCEPTION 'Entrepôt % hors de l''organisation %', NEW.warehouse_id, NEW.organization_id;
  END IF;

  IF NEW.movement_type = 'ANNULATION' THEN
    SELECT * INTO v_orig FROM stock_movements WHERE id = NEW.reversal_of_id;
    IF v_orig.lot_id <> NEW.lot_id OR v_orig.warehouse_id <> NEW.warehouse_id OR v_orig.quantity <> NEW.quantity THEN
      RAISE EXCEPTION 'Une annulation doit reprendre lot, entrepôt et quantité du mouvement %', v_orig.id;
    END IF;
    IF NEW.direction <> -v_orig.direction THEN
      RAISE EXCEPTION 'Une annulation doit être de sens opposé au mouvement %', v_orig.id;
    END IF;
    IF v_orig.movement_type = 'ANNULATION' THEN
      RAISE EXCEPTION 'On n''annule pas une annulation';
    END IF;
    IF EXISTS (SELECT 1 FROM stock_movements WHERE reversal_of_id = NEW.reversal_of_id) THEN
      RAISE EXCEPTION 'Le mouvement % est déjà annulé', v_orig.id USING ERRCODE = '23505';
    END IF;
  END IF;

  -- Sorties : entrepôt gelé (RG-17) et lot non libéré (RG-13) interdits,
  -- sauf destruction et annulation.
  IF NEW.direction = -1 AND NEW.movement_type NOT IN ('DESTRUCTION','ANNULATION','PERTE') THEN
    IF v_wh.is_frozen THEN
      RAISE EXCEPTION 'Entrepôt % gelé pour inventaire', v_wh.code;
    END IF;
    IF v_lot.status <> 'LIBERE' THEN
      RAISE EXCEPTION 'Lot % au statut % : sortie interdite', v_lot.lot_number, v_lot.status;
    END IF;
    IF v_lot.expiry_date IS NOT NULL AND v_lot.expiry_date < CURRENT_DATE THEN
      RAISE EXCEPTION 'Lot % expiré le % : sortie interdite', v_lot.lot_number, v_lot.expiry_date;
    END IF;
  END IF;

  INSERT INTO stock_balances (organization_id, warehouse_id, product_id, lot_id)
  VALUES (NEW.organization_id, NEW.warehouse_id, NEW.product_id, NEW.lot_id)
  ON CONFLICT (warehouse_id, lot_id) DO NOTHING;

  SELECT * INTO v_bal FROM stock_balances
   WHERE warehouse_id = NEW.warehouse_id AND lot_id = NEW.lot_id
   FOR UPDATE;

  UPDATE stock_balances
     SET qty_physical  = qty_physical + NEW.direction * NEW.quantity,
         -- coût moyen pondéré recalculé sur les entrées valorisées (RG-19)
         avg_unit_cost = CASE
           WHEN NEW.direction = 1 AND NEW.unit_cost IS NOT NULL AND qty_physical + NEW.quantity > 0
             THEN (qty_physical * avg_unit_cost + NEW.quantity * NEW.unit_cost) / (qty_physical + NEW.quantity)
           ELSE avg_unit_cost END,
         version    = version + 1,
         updated_at = now()
   WHERE id = v_bal.id;
  -- Les CHECK de stock_balances rejettent tout solde négatif ou
  -- toute sortie qui entamerait du stock réservé ou bloqué.
  RETURN NEW;
END $$;

CREATE TRIGGER stock_movements_apply
  BEFORE INSERT ON stock_movements
  FOR EACH ROW EXECUTE FUNCTION apply_stock_movement();

CREATE TABLE stock_reservations (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  balance_id      BIGINT NOT NULL REFERENCES stock_balances(id),
  request_item_id BIGINT,                               -- FK ajoutée après request_items
  emergency_operation_id BIGINT,                        -- FK ajoutée après emergency_operations
  quantity        NUMERIC(14,3) NOT NULL CHECK (quantity > 0),
  status          TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','CONSOMMEE','LIBEREE','EXPIREE')),
  priority        SMALLINT NOT NULL DEFAULT 5 CHECK (priority BETWEEN 1 AND 9),  -- 1 = urgence
  expires_at      TIMESTAMPTZ NOT NULL,
  created_by      BIGINT NOT NULL REFERENCES users(id),
  created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  closed_at       TIMESTAMPTZ,
  CHECK ((status = 'ACTIVE') = (closed_at IS NULL)),
  CHECK (request_item_id IS NOT NULL OR emergency_operation_id IS NOT NULL)
);
CREATE INDEX stock_reservations_active_idx ON stock_reservations(expires_at) WHERE status = 'ACTIVE';
CREATE INDEX stock_reservations_item_idx ON stock_reservations(request_item_id);
CREATE INDEX stock_reservations_balance_idx ON stock_reservations(balance_id) WHERE status = 'ACTIVE';

-- Maintien de qty_reserved à partir des réservations actives.
CREATE FUNCTION apply_stock_reservation() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
  v_delta NUMERIC(14,3) := 0;
BEGIN
  IF TG_OP = 'INSERT' THEN
    IF NEW.status <> 'ACTIVE' THEN
      RAISE EXCEPTION 'Une réservation est créée au statut ACTIVE';
    END IF;
    v_delta := NEW.quantity;
  ELSIF TG_OP = 'UPDATE' THEN
    IF OLD.status <> 'ACTIVE' THEN
      RAISE EXCEPTION 'Réservation % déjà close (%)', OLD.id, OLD.status;
    END IF;
    IF NEW.quantity <> OLD.quantity OR NEW.balance_id <> OLD.balance_id THEN
      RAISE EXCEPTION 'Quantité et solde d''une réservation ne se modifient pas : libérer puis réserver';
    END IF;
    IF NEW.status <> 'ACTIVE' THEN
      v_delta := -OLD.quantity;
      NEW.closed_at := COALESCE(NEW.closed_at, now());
    END IF;
  ELSE
    RAISE EXCEPTION 'Suppression de réservation interdite';
  END IF;

  IF v_delta <> 0 THEN
    UPDATE stock_balances
       SET qty_reserved = qty_reserved + v_delta,
           version = version + 1,
           updated_at = now()
     WHERE id = COALESCE(NEW.balance_id, OLD.balance_id);
  END IF;
  RETURN NEW;
END $$;

CREATE TRIGGER stock_reservations_apply
  BEFORE INSERT OR UPDATE OR DELETE ON stock_reservations
  FOR EACH ROW EXECUTE FUNCTION apply_stock_reservation();

-- Inventaires physiques (RG-17)
CREATE TABLE inventories (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  warehouse_id    BIGINT NOT NULL REFERENCES warehouses(id),
  number          VARCHAR(40) NOT NULL UNIQUE,
  inventory_type  TEXT NOT NULL CHECK (inventory_type IN ('COMPLET','TOURNANT','CIBLE')),
  status          TEXT NOT NULL DEFAULT 'OUVERT' CHECK (status IN ('OUVERT','COMPTAGE','A_VALIDER','VALIDE','ANNULE')),
  started_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  closed_at       TIMESTAMPTZ,
  created_by      BIGINT NOT NULL REFERENCES users(id),
  validated_by    BIGINT REFERENCES users(id),
  CHECK (validated_by IS NULL OR validated_by <> created_by),  -- RG-02
  notes           TEXT,
  submitted_at    TIMESTAMPTZ,
  status_reason   TEXT
);
CREATE UNIQUE INDEX inventories_one_open_per_wh ON inventories(warehouse_id) WHERE status IN ('OUVERT','COMPTAGE','A_VALIDER');

CREATE TABLE inventory_lines (
  id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  inventory_id  BIGINT NOT NULL REFERENCES inventories(id) ON DELETE CASCADE,
  lot_id        BIGINT NOT NULL REFERENCES stock_lots(id),
  qty_theoretical NUMERIC(14,3) NOT NULL,              -- photo du solde à l'ouverture
  qty_counted   NUMERIC(14,3) CHECK (qty_counted >= 0),
  counted_by    BIGINT REFERENCES users(id),
  counted_at    TIMESTAMPTZ,
  variance_reason TEXT,
  UNIQUE (inventory_id, lot_id),
  unit_cost     NUMERIC(16,4) CHECK (unit_cost >= 0)           -- coût moyen à l'ouverture, pour valoriser l'écart
);

-- Transferts entre entrepôts (RG-16)
CREATE TABLE transfers (
  id                    BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id       BIGINT NOT NULL REFERENCES organizations(id),
  number                VARCHAR(40) NOT NULL UNIQUE,
  source_warehouse_id   BIGINT NOT NULL REFERENCES warehouses(id),
  dest_warehouse_id     BIGINT NOT NULL REFERENCES warehouses(id),
  dest_organization_id  BIGINT NOT NULL REFERENCES organizations(id),  -- transfert INSP <-> COUSP possible
  status                TEXT NOT NULL DEFAULT 'BROUILLON' CHECK (status IN ('BROUILLON','A_VALIDER','VALIDE','EXPEDIE','RECU','RECU_AVEC_ECART','ANNULE')),
  request_id            BIGINT,
  mission_id            BIGINT,
  shipped_at            TIMESTAMPTZ,
  received_at           TIMESTAMPTZ,
  created_by            BIGINT NOT NULL REFERENCES users(id),
  created_at            TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (source_warehouse_id <> dest_warehouse_id),
  validated_by          BIGINT REFERENCES users(id),
  shipped_by            BIGINT REFERENCES users(id),
  received_by           BIGINT REFERENCES users(id),
  notes                 TEXT,
  status_reason         TEXT,
  CONSTRAINT transfers_validator_check CHECK (validated_by IS NULL OR validated_by <> created_by)  -- RG-02
);

CREATE TABLE transfer_lines (
  id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  transfer_id   BIGINT NOT NULL REFERENCES transfers(id) ON DELETE CASCADE,
  lot_id        BIGINT NOT NULL REFERENCES stock_lots(id),
  qty_shipped   NUMERIC(14,3) NOT NULL CHECK (qty_shipped > 0),
  qty_received  NUMERIC(14,3) CHECK (qty_received >= 0),
  discrepancy_reason TEXT,
  CHECK (qty_received IS NULL OR qty_received = qty_shipped OR discrepancy_reason IS NOT NULL),
  unit_cost     NUMERIC(16,4) CHECK (unit_cost >= 0)           -- coût moyen à l'expédition, repris à l'entrée (RG-16)
);

-- ---------------------------------------------------------------------
-- 6. Demandes logistiques
-- ---------------------------------------------------------------------

CREATE TABLE logistics_requests (
  id                     BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id        BIGINT NOT NULL REFERENCES organizations(id),
  number                 VARCHAR(40) NOT NULL UNIQUE,           -- DEM-INSP-2026-000123
  requester_id           BIGINT NOT NULL REFERENCES users(id),
  department_id          BIGINT NOT NULL REFERENCES departments(id),
  destination_site_id    BIGINT NOT NULL REFERENCES sites(id),
  preferred_warehouse_id BIGINT REFERENCES warehouses(id),
  emergency_operation_id BIGINT,                                -- FK ajoutée plus bas
  priority               TEXT NOT NULL DEFAULT 'NORMALE' CHECK (priority IN ('NORMALE','HAUTE','URGENTE')),
  status                 TEXT NOT NULL DEFAULT 'BROUILLON' CHECK (status IN (
                           'BROUILLON','SOUMISE','EN_VALIDATION','APPROUVEE','EN_PREPARATION','EXPEDIEE',
                           'LIVREE','PARTIELLEMENT_SERVIE','CLOTUREE','REJETEE','ANNULEE')),
  current_step_id        BIGINT REFERENCES workflow_steps(id),
  needed_by              DATE,
  justification          TEXT,
  allow_partial          BOOLEAN NOT NULL DEFAULT FALSE,        -- RG-21 / RG-24
  estimated_amount       NUMERIC(16,2) NOT NULL DEFAULT 0,
  client_op_id           UUID UNIQUE,
  submitted_at           TIMESTAMPTZ,
  approved_at            TIMESTAMPTZ,
  closed_at              TIMESTAMPTZ,
  created_at             TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at             TIMESTAMPTZ NOT NULL DEFAULT now(),
  version                BIGINT NOT NULL DEFAULT 0,
  CHECK (status = 'BROUILLON' OR submitted_at IS NOT NULL)
);
CREATE INDEX logistics_requests_status_idx ON logistics_requests(organization_id, status);
CREATE INDEX logistics_requests_requester_idx ON logistics_requests(requester_id, created_at DESC);

CREATE TABLE request_items (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  request_id      BIGINT NOT NULL REFERENCES logistics_requests(id) ON DELETE CASCADE,
  product_id      BIGINT NOT NULL REFERENCES products(id),
  qty_requested   NUMERIC(14,3) NOT NULL CHECK (qty_requested > 0),
  qty_approved    NUMERIC(14,3) CHECK (qty_approved >= 0),
  qty_reserved    NUMERIC(14,3) NOT NULL DEFAULT 0 CHECK (qty_reserved >= 0),
  qty_shipped     NUMERIC(14,3) NOT NULL DEFAULT 0 CHECK (qty_shipped >= 0),
  qty_received    NUMERIC(14,3) NOT NULL DEFAULT 0 CHECK (qty_received >= 0),
  source_warehouse_id BIGINT REFERENCES warehouses(id),
  comment         TEXT,
  UNIQUE (request_id, product_id),
  CHECK (qty_approved IS NULL OR qty_approved <= qty_requested),
  CHECK (qty_shipped <= COALESCE(qty_approved, qty_requested)),
  CHECK (qty_received <= qty_shipped)
);
CREATE INDEX request_items_product_idx ON request_items(product_id);

ALTER TABLE stock_reservations
  ADD CONSTRAINT stock_reservations_item_fk FOREIGN KEY (request_item_id) REFERENCES request_items(id);

CREATE TABLE request_status_history (
  id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  request_id  BIGINT NOT NULL REFERENCES logistics_requests(id),
  from_status TEXT,
  to_status   TEXT NOT NULL,
  changed_by  BIGINT NOT NULL REFERENCES users(id),
  reason      TEXT,
  changed_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (to_status NOT IN ('REJETEE','ANNULEE') OR reason IS NOT NULL)
);
CREATE INDEX request_status_history_req_idx ON request_status_history(request_id, changed_at);

CREATE TRIGGER request_status_history_immutable
  BEFORE UPDATE OR DELETE ON request_status_history
  FOR EACH ROW EXECUTE FUNCTION forbid_update_delete();

-- Transitions autorisées (RG-20), vérifiées en base en plus du service.
CREATE TABLE request_transitions (
  from_status TEXT NOT NULL,
  to_status   TEXT NOT NULL,
  PRIMARY KEY (from_status, to_status)
);
INSERT INTO request_transitions VALUES
  ('BROUILLON','SOUMISE'), ('BROUILLON','ANNULEE'),
  ('SOUMISE','EN_VALIDATION'), ('SOUMISE','ANNULEE'),
  ('EN_VALIDATION','EN_VALIDATION'), ('EN_VALIDATION','APPROUVEE'),
  ('EN_VALIDATION','REJETEE'), ('EN_VALIDATION','BROUILLON'),
  ('APPROUVEE','EN_PREPARATION'), ('APPROUVEE','ANNULEE'),
  ('EN_PREPARATION','EXPEDIEE'),
  ('EXPEDIEE','LIVREE'),
  ('LIVREE','PARTIELLEMENT_SERVIE'), ('LIVREE','CLOTUREE'),
  ('PARTIELLEMENT_SERVIE','EN_PREPARATION'), ('PARTIELLEMENT_SERVIE','CLOTUREE'),
  ('APPROUVEE','EN_VALIDATION');   -- RG-50 : réservation préemptée, retour en arbitrage (migration 2026_12_03_000003)

CREATE FUNCTION check_request_transition() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF NEW.status IS DISTINCT FROM OLD.status THEN
    IF NOT EXISTS (SELECT 1 FROM request_transitions WHERE from_status = OLD.status AND to_status = NEW.status) THEN
      RAISE EXCEPTION 'Transition % -> % interdite pour la demande %', OLD.status, NEW.status, OLD.number;
    END IF;
    INSERT INTO request_status_history (request_id, from_status, to_status, changed_by, reason)
    VALUES (NEW.id, OLD.status, NEW.status,
            COALESCE(current_app_user(), NEW.requester_id),
            NULLIF(current_setting('app.transition_reason', true), ''));
  END IF;
  NEW.version := OLD.version + 1;
  NEW.updated_at := now();
  RETURN NEW;
END $$;

CREATE TRIGGER logistics_requests_transition
  BEFORE UPDATE ON logistics_requests
  FOR EACH ROW EXECUTE FUNCTION check_request_transition();

-- ---------------------------------------------------------------------
-- 7. Approvisionnement et achats
-- ---------------------------------------------------------------------

CREATE TABLE suppliers (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  code            VARCHAR(30)  NOT NULL UNIQUE,
  name            VARCHAR(200) NOT NULL,
  rccm            VARCHAR(50),                         -- registre du commerce
  id_nat          VARCHAR(50),
  tax_number      VARCHAR(50),
  email           CITEXT,
  phone           VARCHAR(30),
  address         TEXT,
  is_active       BOOLEAN NOT NULL DEFAULT TRUE,
  created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

ALTER TABLE stock_lots
  ADD CONSTRAINT stock_lots_supplier_fk FOREIGN KEY (supplier_id) REFERENCES suppliers(id);

CREATE TABLE purchase_requests (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  number          VARCHAR(40) NOT NULL UNIQUE,
  origin_request_id BIGINT REFERENCES logistics_requests(id),   -- RG-24
  department_id   BIGINT REFERENCES departments(id),
  status          TEXT NOT NULL DEFAULT 'BROUILLON' CHECK (status IN ('BROUILLON','SOUMISE','EN_VALIDATION','APPROUVEE','EN_CONSULTATION','COMMANDEE','REJETEE','ANNULEE')),
  estimated_amount NUMERIC(16,2) NOT NULL DEFAULT 0 CHECK (estimated_amount >= 0),
  currency        CHAR(3) NOT NULL DEFAULT 'USD',
  budget_line     VARCHAR(50),
  created_by      BIGINT NOT NULL REFERENCES users(id),
  created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  -- Ajouts du module ACH (migration 2026_11_25_000001)
  current_step_id BIGINT REFERENCES workflow_steps(id),           -- étape de validation en cours (RG-04)
  justification   TEXT,
  submitted_at    TIMESTAMPTZ,
  approved_at     TIMESTAMPTZ,
  cancel_reason   TEXT
);

CREATE TABLE purchase_request_items (
  id                  BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  purchase_request_id BIGINT NOT NULL REFERENCES purchase_requests(id) ON DELETE CASCADE,
  product_id          BIGINT NOT NULL REFERENCES products(id),
  quantity            NUMERIC(14,3) NOT NULL CHECK (quantity > 0),
  estimated_unit_price NUMERIC(16,4) CHECK (estimated_unit_price >= 0),
  request_item_id     BIGINT REFERENCES request_items(id)
);

CREATE TABLE quotations (
  id                  BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  purchase_request_id BIGINT NOT NULL REFERENCES purchase_requests(id),
  supplier_id         BIGINT NOT NULL REFERENCES suppliers(id),
  total_amount        NUMERIC(16,2) NOT NULL CHECK (total_amount >= 0),
  currency            CHAR(3) NOT NULL DEFAULT 'USD',
  delivery_days       INTEGER CHECK (delivery_days >= 0),
  valid_until         DATE,
  is_selected         BOOLEAN NOT NULL DEFAULT FALSE,
  selection_reason    TEXT,
  received_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (purchase_request_id, supplier_id),
  CHECK (NOT is_selected OR selection_reason IS NOT NULL)
);
CREATE UNIQUE INDEX quotations_one_selected ON quotations(purchase_request_id) WHERE is_selected;

CREATE TABLE purchase_orders (
  id                  BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id     BIGINT NOT NULL REFERENCES organizations(id),
  number              VARCHAR(40) NOT NULL UNIQUE,
  purchase_request_id BIGINT REFERENCES purchase_requests(id),
  quotation_id        BIGINT REFERENCES quotations(id),
  supplier_id         BIGINT NOT NULL REFERENCES suppliers(id),
  delivery_warehouse_id BIGINT NOT NULL REFERENCES warehouses(id),
  status              TEXT NOT NULL DEFAULT 'BROUILLON' CHECK (status IN ('BROUILLON','A_VALIDER','VALIDE','ENVOYE','PARTIELLEMENT_RECU','RECU','CLOTURE','ANNULE')),
  total_amount        NUMERIC(16,2) NOT NULL DEFAULT 0 CHECK (total_amount >= 0),
  currency            CHAR(3) NOT NULL DEFAULT 'USD',
  expected_date       DATE,
  created_by          BIGINT NOT NULL REFERENCES users(id),
  validated_by        BIGINT REFERENCES users(id),
  created_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
  -- Ajouts du module ACH (migration 2026_11_25_000001)
  validated_at        TIMESTAMPTZ,
  sent_at             TIMESTAMPTZ,
  closed_at           TIMESTAMPTZ,
  status_reason       TEXT,                                      -- motif de rejet, d'annulation ou de clôture
  CHECK (validated_by IS NULL OR validated_by <> created_by)    -- RG-02
);
CREATE INDEX purchase_orders_supplier_idx ON purchase_orders(supplier_id);

CREATE TABLE purchase_order_items (
  id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  purchase_order_id BIGINT NOT NULL REFERENCES purchase_orders(id) ON DELETE CASCADE,
  product_id        BIGINT NOT NULL REFERENCES products(id),
  qty_ordered       NUMERIC(14,3) NOT NULL CHECK (qty_ordered > 0),
  qty_received      NUMERIC(14,3) NOT NULL DEFAULT 0 CHECK (qty_received >= 0),
  unit_price        NUMERIC(16,4) NOT NULL CHECK (unit_price >= 0),
  CHECK (qty_received <= qty_ordered)                            -- RG-31 (dérogation = avenant au BC)
);

CREATE TABLE deliveries (
  id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id   BIGINT NOT NULL REFERENCES organizations(id),
  number            VARCHAR(40) NOT NULL UNIQUE,
  purchase_order_id BIGINT REFERENCES purchase_orders(id),        -- NULL pour don ou dotation
  origin_type       TEXT NOT NULL CHECK (origin_type IN ('ACHAT','DON','DOTATION_ETAT','PARTENAIRE')),
  donor_name        VARCHAR(200),
  warehouse_id      BIGINT NOT NULL REFERENCES warehouses(id),
  supplier_delivery_note VARCHAR(80),
  status            TEXT NOT NULL DEFAULT 'BROUILLON' CHECK (status IN ('BROUILLON','VALIDEE','ANNULEE')),
  received_by       BIGINT NOT NULL REFERENCES users(id),
  received_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (origin_type <> 'ACHAT' OR purchase_order_id IS NOT NULL)
);

CREATE TABLE delivery_items (
  id                    BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  delivery_id           BIGINT NOT NULL REFERENCES deliveries(id) ON DELETE CASCADE,
  purchase_order_item_id BIGINT REFERENCES purchase_order_items(id),
  product_id            BIGINT NOT NULL REFERENCES products(id),
  lot_id                BIGINT NOT NULL REFERENCES stock_lots(id),
  quantity              NUMERIC(14,3) NOT NULL CHECK (quantity > 0),
  qty_rejected          NUMERIC(14,3) NOT NULL DEFAULT 0 CHECK (qty_rejected >= 0),
  rejection_reason      TEXT,
  unit_cost             NUMERIC(16,4) CHECK (unit_cost >= 0),
  CHECK (qty_rejected = 0 OR rejection_reason IS NOT NULL)
);

-- ---------------------------------------------------------------------
-- 8. Patrimoine et équipements
-- ---------------------------------------------------------------------

CREATE TABLE assets (
  id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id   BIGINT NOT NULL REFERENCES organizations(id),
  inventory_number  VARCHAR(40) NOT NULL UNIQUE,                 -- RG-40 ORG-SITE-CAT-AAAA-NNNNN
  qr_payload        TEXT NOT NULL UNIQUE,
  product_id        BIGINT REFERENCES products(id),
  category_id       BIGINT NOT NULL REFERENCES categories(id),
  designation       VARCHAR(200) NOT NULL,
  brand             VARCHAR(100),
  model             VARCHAR(100),
  serial_number     VARCHAR(100),
  acquisition_date  DATE,
  acquisition_value NUMERIC(16,2) CHECK (acquisition_value >= 0),
  currency          CHAR(3) NOT NULL DEFAULT 'USD',
  funding_source    VARCHAR(100),                                -- bailleur, budget État
  delivery_item_id  BIGINT REFERENCES delivery_items(id),
  commissioning_date DATE,
  warranty_end      DATE,
  condition         TEXT NOT NULL DEFAULT 'BON' CHECK (condition IN ('NEUF','BON','MOYEN','MAUVAIS','HORS_USAGE')),
  status            TEXT NOT NULL DEFAULT 'DISPONIBLE' CHECK (status IN ('DISPONIBLE','AFFECTE','EN_PANNE','EN_REPARATION','REFORME')),
  site_id           BIGINT NOT NULL REFERENCES sites(id),
  location_detail   VARCHAR(200),
  department_id     BIGINT REFERENCES departments(id),
  useful_life_months INTEGER CHECK (useful_life_months > 0),
  created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (commissioning_date IS NULL OR acquisition_date IS NULL OR commissioning_date >= acquisition_date)
);
CREATE UNIQUE INDEX assets_serial_uq ON assets(brand, model, serial_number) WHERE serial_number IS NOT NULL;
CREATE INDEX assets_status_idx ON assets(organization_id, status);
CREATE INDEX assets_site_idx ON assets(site_id);

CREATE TABLE asset_assignments (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  asset_id        BIGINT NOT NULL REFERENCES assets(id),
  assignee_user_id BIGINT REFERENCES users(id),
  department_id   BIGINT REFERENCES departments(id),
  site_id         BIGINT NOT NULL REFERENCES sites(id),
  document_number VARCHAR(40) NOT NULL UNIQUE,                   -- bon d'affectation
  assigned_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  returned_at     TIMESTAMPTZ,
  return_condition TEXT CHECK (return_condition IN ('NEUF','BON','MOYEN','MAUVAIS','HORS_USAGE')),
  assigned_by     BIGINT NOT NULL REFERENCES users(id),
  CHECK (assignee_user_id IS NOT NULL OR department_id IS NOT NULL),
  CHECK (returned_at IS NULL OR returned_at >= assigned_at)
);
CREATE UNIQUE INDEX asset_assignments_one_active ON asset_assignments(asset_id) WHERE returned_at IS NULL;  -- RG-41

CREATE TABLE asset_events (
  id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  asset_id    BIGINT NOT NULL REFERENCES assets(id),
  event_type  TEXT NOT NULL CHECK (event_type IN ('CREATION','AFFECTATION','RETOUR','TRANSFERT','PANNE','REPARATION','INVENTAIRE','REFORME')),
  from_status TEXT,
  to_status   TEXT,
  details     JSONB NOT NULL DEFAULT '{}'::jsonb,
  performed_by BIGINT NOT NULL REFERENCES users(id),
  occurred_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX asset_events_asset_idx ON asset_events(asset_id, occurred_at DESC);
CREATE TRIGGER asset_events_immutable
  BEFORE UPDATE OR DELETE ON asset_events
  FOR EACH ROW EXECUTE FUNCTION forbid_update_delete();

CREATE FUNCTION forbid_reformed_asset_change() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF OLD.status = 'REFORME' THEN
    RAISE EXCEPTION 'Équipement % réformé : aucune modification possible', OLD.inventory_number;
  END IF;
  NEW.updated_at := now();
  RETURN NEW;
END $$;
CREATE TRIGGER assets_reformed_guard
  BEFORE UPDATE ON assets
  FOR EACH ROW EXECUTE FUNCTION forbid_reformed_asset_change();

CREATE TABLE asset_disposals (
  id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  asset_id      BIGINT NOT NULL UNIQUE REFERENCES assets(id),
  pv_number     VARCHAR(40) NOT NULL UNIQUE,
  reason        TEXT NOT NULL,
  disposal_mode TEXT NOT NULL CHECK (disposal_mode IN ('DESTRUCTION','VENTE','DON','RECYCLAGE')),
  residual_value NUMERIC(16,2) CHECK (residual_value >= 0),
  proposed_by   BIGINT NOT NULL REFERENCES users(id),
  approved_by   BIGINT REFERENCES users(id),
  approved_at   TIMESTAMPTZ,
  CHECK (approved_by IS NULL OR approved_by <> proposed_by)
);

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

-- ---------------------------------------------------------------------
-- 9. Parc automobile et carburant
-- ---------------------------------------------------------------------

CREATE TABLE vehicles (
  id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id   BIGINT NOT NULL REFERENCES organizations(id),
  asset_id          BIGINT UNIQUE REFERENCES assets(id),          -- le véhicule est aussi un bien patrimonial
  plate_number      VARCHAR(20) NOT NULL UNIQUE,
  chassis_number    VARCHAR(50) UNIQUE,
  brand             VARCHAR(100),
  model             VARCHAR(100),
  vehicle_type      TEXT NOT NULL CHECK (vehicle_type IN ('BERLINE','4X4','PICKUP','MINIBUS','CAMION','MOTO','AMBULANCE','BATEAU')),
  fuel_type         TEXT NOT NULL CHECK (fuel_type IN ('ESSENCE','DIESEL','HYBRIDE','ELECTRIQUE')),
  tank_capacity_l   NUMERIC(8,2) CHECK (tank_capacity_l > 0),
  current_odometer_km INTEGER NOT NULL DEFAULT 0 CHECK (current_odometer_km >= 0),
  home_site_id      BIGINT NOT NULL REFERENCES sites(id),
  status            TEXT NOT NULL DEFAULT 'DISPONIBLE' CHECK (status IN ('DISPONIBLE','EN_MISSION','EN_MAINTENANCE','IMMOBILISE','REFORME')),
  created_at        TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE vehicle_documents (
  id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  vehicle_id    BIGINT NOT NULL REFERENCES vehicles(id),
  doc_type      TEXT NOT NULL CHECK (doc_type IN ('ASSURANCE','CONTROLE_TECHNIQUE','VIGNETTE','CARTE_ROSE','AUTORISATION')),
  reference     VARCHAR(80),
  valid_from    DATE NOT NULL,
  valid_to      DATE NOT NULL,
  CHECK (valid_to >= valid_from)
);
CREATE INDEX vehicle_documents_validity_idx ON vehicle_documents(vehicle_id, doc_type, valid_to DESC);  -- RG-44

CREATE TABLE drivers (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  user_id         BIGINT UNIQUE REFERENCES users(id),
  full_name       VARCHAR(200) NOT NULL,
  license_number  VARCHAR(50) NOT NULL UNIQUE,
  license_categories VARCHAR(20) NOT NULL,
  license_valid_to DATE NOT NULL,
  is_active       BOOLEAN NOT NULL DEFAULT TRUE
);

CREATE TABLE missions (
  id               BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id  BIGINT NOT NULL REFERENCES organizations(id),
  number           VARCHAR(40) NOT NULL UNIQUE,
  purpose          TEXT NOT NULL,
  requested_by     BIGINT NOT NULL REFERENCES users(id),
  vehicle_id       BIGINT REFERENCES vehicles(id),
  driver_id        BIGINT REFERENCES drivers(id),
  emergency_operation_id BIGINT,
  origin_site_id   BIGINT NOT NULL REFERENCES sites(id),
  destination      TEXT NOT NULL,
  planned_period   TSTZRANGE NOT NULL,
  status           TEXT NOT NULL DEFAULT 'DEMANDEE' CHECK (status IN ('DEMANDEE','PLANIFIEE','EN_COURS','TERMINEE','CLOTUREE','REJETEE','ANNULEE')),
  odometer_start   INTEGER CHECK (odometer_start >= 0),
  odometer_end     INTEGER,
  fuel_start_l     NUMERIC(8,2),
  fuel_end_l       NUMERIC(8,2),
  departed_at      TIMESTAMPTZ,
  returned_at      TIMESTAMPTZ,
  distance_km      INTEGER GENERATED ALWAYS AS (odometer_end - odometer_start) STORED,
  created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
  -- Ajouts du module FLT (migration 2026_12_03_000001)
  status_reason    TEXT,                                          -- motif de rejet ou d'annulation
  odometer_note    TEXT,                                          -- motif d'un compteur de départ inférieur au dernier relevé
  CHECK (NOT isempty(planned_period)),
  CHECK (odometer_end IS NULL OR odometer_end >= odometer_start),           -- RG-43
  CHECK (status NOT IN ('PLANIFIEE','EN_COURS','TERMINEE','CLOTUREE') OR (vehicle_id IS NOT NULL AND driver_id IS NOT NULL)),
  CHECK (status NOT IN ('EN_COURS','TERMINEE','CLOTUREE') OR odometer_start IS NOT NULL),
  CHECK (status NOT IN ('TERMINEE','CLOTUREE') OR odometer_end IS NOT NULL),
  -- RG-42 : pas de double affectation d'un véhicule ou d'un chauffeur
  CONSTRAINT missions_vehicle_no_overlap EXCLUDE USING gist (vehicle_id WITH =, planned_period WITH &&)
    WHERE (status IN ('PLANIFIEE','EN_COURS')),
  CONSTRAINT missions_driver_no_overlap EXCLUDE USING gist (driver_id WITH =, planned_period WITH &&)
    WHERE (status IN ('PLANIFIEE','EN_COURS'))
);
CREATE INDEX missions_vehicle_idx ON missions(vehicle_id, created_at DESC);

CREATE TABLE fuel_records (
  id             BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  vehicle_id     BIGINT NOT NULL REFERENCES vehicles(id),
  mission_id     BIGINT REFERENCES missions(id),
  record_type    TEXT NOT NULL CHECK (record_type IN ('PLEIN','DOTATION','BON_CARBURANT')),
  liters         NUMERIC(8,2) NOT NULL CHECK (liters > 0),
  unit_price     NUMERIC(12,4) CHECK (unit_price >= 0),
  currency       CHAR(3) NOT NULL DEFAULT 'CDF',
  odometer_km    INTEGER NOT NULL CHECK (odometer_km >= 0),
  station        VARCHAR(200),
  voucher_number VARCHAR(40),
  is_full_tank   BOOLEAN NOT NULL DEFAULT TRUE,
  recorded_by    BIGINT NOT NULL REFERENCES users(id),
  occurred_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  client_op_id   UUID UNIQUE
);
CREATE INDEX fuel_records_vehicle_idx ON fuel_records(vehicle_id, occurred_at);

-- ---------------------------------------------------------------------
-- 10. Maintenance
-- ---------------------------------------------------------------------

CREATE TABLE maintenance_plans (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  asset_id        BIGINT REFERENCES assets(id),
  vehicle_id      BIGINT REFERENCES vehicles(id),
  name            VARCHAR(200) NOT NULL,
  interval_days   INTEGER CHECK (interval_days > 0),
  interval_km     INTEGER CHECK (interval_km > 0),
  last_done_at    DATE,
  last_done_km    INTEGER,
  next_due_at     DATE,
  next_due_km     INTEGER,
  is_active       BOOLEAN NOT NULL DEFAULT TRUE,
  CHECK ((asset_id IS NULL) <> (vehicle_id IS NULL)),
  CHECK (interval_days IS NOT NULL OR interval_km IS NOT NULL)
);

CREATE TABLE maintenance_tickets (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  number          VARCHAR(40) NOT NULL UNIQUE,
  asset_id        BIGINT REFERENCES assets(id),
  vehicle_id      BIGINT REFERENCES vehicles(id),
  plan_id         BIGINT REFERENCES maintenance_plans(id),
  ticket_type     TEXT NOT NULL CHECK (ticket_type IN ('CORRECTIVE','PREVENTIVE')),
  priority        TEXT NOT NULL DEFAULT 'NORMALE' CHECK (priority IN ('BASSE','NORMALE','HAUTE','CRITIQUE')),
  description     TEXT NOT NULL,
  status          TEXT NOT NULL DEFAULT 'OUVERT' CHECK (status IN ('OUVERT','AFFECTE','EN_COURS','EN_ATTENTE_PIECES','RESOLU','VALIDE','ANNULE')),
  previous_asset_status TEXT,                                     -- RG-45 : statut à restaurer
  reported_by     BIGINT NOT NULL REFERENCES users(id),
  technician_id   BIGINT REFERENCES users(id),
  external_provider VARCHAR(200),
  scheduled_for   TIMESTAMPTZ,
  resolved_at     TIMESTAMPTZ,
  validated_by    BIGINT REFERENCES users(id),
  labor_cost      NUMERIC(16,2) NOT NULL DEFAULT 0 CHECK (labor_cost >= 0),
  currency        CHAR(3) NOT NULL DEFAULT 'USD',
  resolution_notes TEXT,
  created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  -- Ajouts du module MNT (migration 2026_12_03_000002)
  status_reason   TEXT,                                           -- motif d'annulation ou de rejet de la réparation
  resolved_by     BIGINT REFERENCES users(id),                    -- RG-02 : le valideur est un autre utilisateur
  CHECK ((asset_id IS NULL) <> (vehicle_id IS NULL)),
  CHECK (status NOT IN ('RESOLU','VALIDE') OR resolution_notes IS NOT NULL)
);
CREATE INDEX maintenance_tickets_status_idx ON maintenance_tickets(organization_id, status);

CREATE TABLE maintenance_parts (
  id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  ticket_id     BIGINT NOT NULL REFERENCES maintenance_tickets(id),
  stock_movement_id BIGINT REFERENCES stock_movements(id),       -- pièce sortie du stock
  description   VARCHAR(200) NOT NULL,
  quantity      NUMERIC(14,3) NOT NULL CHECK (quantity > 0),
  unit_cost     NUMERIC(16,4) CHECK (unit_cost >= 0)
);

-- ---------------------------------------------------------------------
-- 11. Opérations d'urgence COUSP
-- ---------------------------------------------------------------------

CREATE TABLE emergency_operations (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  code            VARCHAR(40) NOT NULL UNIQUE,                    -- URG-2026-MPOX-NK
  name            VARCHAR(200) NOT NULL,
  hazard          VARCHAR(100) NOT NULL,                          -- choléra, Ebola, mpox, inondation...
  province_id     BIGINT NOT NULL REFERENCES provinces(id),
  zone_description TEXT,
  status          TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('PREPARATION','ACTIVE','DESESCALADE','CLOTUREE')),
  started_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  ended_at        TIMESTAMPTZ,
  coordinator_id  BIGINT NOT NULL REFERENCES users(id),
  final_report_attachment_id BIGINT,
  -- Ajouts du module URG (migration 2026_12_03_000003)
  closing_notes   TEXT,                                           -- bilan de fin d'intervention (RG-51)
  created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (status <> 'CLOTUREE' OR ended_at IS NOT NULL)
);

CREATE TABLE emergency_needs (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  operation_id    BIGINT NOT NULL REFERENCES emergency_operations(id),
  product_id      BIGINT NOT NULL REFERENCES products(id),
  qty_needed      NUMERIC(14,3) NOT NULL CHECK (qty_needed > 0),
  assessed_by     BIGINT NOT NULL REFERENCES users(id),
  assessed_at     TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE emergency_teams (
  operation_id    BIGINT NOT NULL REFERENCES emergency_operations(id),
  user_id         BIGINT NOT NULL REFERENCES users(id),
  team_role       VARCHAR(100) NOT NULL,
  deployed_from   DATE NOT NULL,
  deployed_to     DATE,
  PRIMARY KEY (operation_id, user_id, deployed_from)
);

ALTER TABLE logistics_requests ADD CONSTRAINT logistics_requests_emergency_fk
  FOREIGN KEY (emergency_operation_id) REFERENCES emergency_operations(id);
ALTER TABLE stock_reservations ADD CONSTRAINT stock_reservations_emergency_fk
  FOREIGN KEY (emergency_operation_id) REFERENCES emergency_operations(id);
ALTER TABLE missions ADD CONSTRAINT missions_emergency_fk
  FOREIGN KEY (emergency_operation_id) REFERENCES emergency_operations(id);
ALTER TABLE transfers ADD CONSTRAINT transfers_request_fk
  FOREIGN KEY (request_id) REFERENCES logistics_requests(id);
ALTER TABLE transfers ADD CONSTRAINT transfers_mission_fk
  FOREIGN KEY (mission_id) REFERENCES missions(id);

-- Expéditions (suivi colis / chargements vers le terrain)
CREATE TABLE shipments (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  number          VARCHAR(40) NOT NULL UNIQUE,
  request_id      BIGINT REFERENCES logistics_requests(id),
  transfer_id     BIGINT REFERENCES transfers(id),
  mission_id      BIGINT REFERENCES missions(id),
  carrier         VARCHAR(200),                                   -- si transport externe (avion, fret)
  waybill_number  VARCHAR(80),
  status          TEXT NOT NULL DEFAULT 'PREPAREE' CHECK (status IN ('PREPAREE','EN_TRANSIT','LIVREE','LIVREE_AVEC_ECART','PERDUE')),
  dispatched_at   TIMESTAMPTZ,
  delivered_at    TIMESTAMPTZ,
  received_by_name VARCHAR(200),
  -- Ajouts du module URG (migration 2026_12_03_000003)
  created_by      BIGINT REFERENCES users(id),
  created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (request_id IS NOT NULL OR transfer_id IS NOT NULL)
);

CREATE TABLE shipment_events (
  id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  shipment_id BIGINT NOT NULL REFERENCES shipments(id),
  status      TEXT NOT NULL,
  location    TEXT,
  latitude    NUMERIC(9,6),
  longitude   NUMERIC(9,6),
  note        TEXT,
  recorded_by BIGINT NOT NULL REFERENCES users(id),
  occurred_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX shipment_events_idx ON shipment_events(shipment_id, occurred_at);

-- ---------------------------------------------------------------------
-- 12. Transverse : pièces jointes, notifications, synchronisation, audit
-- ---------------------------------------------------------------------

CREATE TABLE attachments (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  owner_type      TEXT NOT NULL,                                  -- DELIVERY, PURCHASE_ORDER, ASSET_DISPOSAL ...
  owner_id        BIGINT NOT NULL,
  doc_type        TEXT NOT NULL CHECK (doc_type IN ('FACTURE','BON_LIVRAISON','PV','BON_COMMANDE','PHOTO','CERTIFICAT','AUTRE')),
  file_name       VARCHAR(255) NOT NULL,
  mime_type       VARCHAR(100) NOT NULL,
  size_bytes      BIGINT NOT NULL CHECK (size_bytes > 0 AND size_bytes <= 26214400),   -- 25 Mo
  storage_key     TEXT NOT NULL UNIQUE,
  sha256          CHAR(64) NOT NULL,                              -- RG-32
  uploaded_by     BIGINT NOT NULL REFERENCES users(id),
  uploaded_at     TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX attachments_owner_idx ON attachments(owner_type, owner_id);

ALTER TABLE emergency_operations ADD CONSTRAINT emergency_operations_report_fk
  FOREIGN KEY (final_report_attachment_id) REFERENCES attachments(id);

CREATE TABLE notifications (
  id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  user_id       BIGINT NOT NULL REFERENCES users(id),
  category      TEXT NOT NULL CHECK (category IN ('VALIDATION','ALERTE_STOCK','PEREMPTION','MAINTENANCE','MISSION','URGENCE','SYSTEME')),
  severity      TEXT NOT NULL DEFAULT 'INFO' CHECK (severity IN ('INFO','ATTENTION','CRITIQUE')),
  template_key  VARCHAR(100) NOT NULL,                            -- ex. stock.below_minimum, rendu dans la langue du destinataire
  params        JSONB NOT NULL DEFAULT '{}'::jsonb,
  title         VARCHAR(200) NOT NULL,                          -- rendu à l'envoi dans users.preferred_locale
  body          TEXT,
  link          TEXT,
  dedup_key     VARCHAR(200),                                     -- évite de répéter la même alerte
  channels      TEXT[] NOT NULL DEFAULT '{IN_APP}',
  read_at       TIMESTAMPTZ,
  created_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (user_id, dedup_key)
);
CREATE INDEX notifications_unread_idx ON notifications(user_id, created_at DESC) WHERE read_at IS NULL;

-- Journal des opérations reçues des clients hors ligne (idempotence).
CREATE TABLE sync_operations (
  client_op_id    UUID PRIMARY KEY,
  device_id       UUID NOT NULL,
  user_id         BIGINT NOT NULL REFERENCES users(id),
  op_type         VARCHAR(60) NOT NULL,                           -- stock.receive, request.create, fuel.record ...
  payload         JSONB NOT NULL,
  base_version    BIGINT,                                         -- version vue par le client
  client_created_at TIMESTAMPTZ NOT NULL,
  received_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  result          TEXT NOT NULL CHECK (result IN ('ACCEPTEE','REJETEE','CONFLIT','RESOLUE')),
  result_code     VARCHAR(60),
  result_payload  JSONB,
  resolved_by     BIGINT REFERENCES users(id),
  resolved_at     TIMESTAMPTZ
);
CREATE INDEX sync_operations_conflicts_idx ON sync_operations(user_id) WHERE result = 'CONFLIT';

CREATE TABLE devices (
  id            UUID PRIMARY KEY,
  user_id       BIGINT NOT NULL REFERENCES users(id),
  label         VARCHAR(100),
  last_sync_at  TIMESTAMPTZ,
  last_pull_cursor BIGINT NOT NULL DEFAULT 0,
  revoked_at    TIMESTAMPTZ
);

-- Flux de changements pour le pull des clients (curseur monotone).
CREATE TABLE change_feed (
  seq           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT NOT NULL,
  entity        VARCHAR(60) NOT NULL,
  entity_id     BIGINT NOT NULL,
  op            CHAR(1) NOT NULL CHECK (op IN ('I','U','D')),
  changed_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX change_feed_org_seq_idx ON change_feed(organization_id, seq);

-- Numérotation séquentielle sans trou par organisation, type et année.
CREATE TABLE number_sequences (
  organization_id BIGINT NOT NULL REFERENCES organizations(id),
  doc_type        VARCHAR(10) NOT NULL,                           -- DEM, BC, BL, TRF, INV, MIS, TCK ...
  year            SMALLINT NOT NULL,
  last_value      INTEGER NOT NULL DEFAULT 0,
  PRIMARY KEY (organization_id, doc_type, year)
);

CREATE FUNCTION next_document_number(p_org BIGINT, p_type TEXT, p_year INT DEFAULT EXTRACT(YEAR FROM now())::INT)
RETURNS TEXT LANGUAGE plpgsql AS $$
DECLARE
  v_val INT;
  v_code TEXT;
BEGIN
  INSERT INTO number_sequences (organization_id, doc_type, year, last_value)
  VALUES (p_org, p_type, p_year, 1)
  ON CONFLICT (organization_id, doc_type, year)
  DO UPDATE SET last_value = number_sequences.last_value + 1
  RETURNING last_value INTO v_val;
  SELECT code INTO v_code FROM organizations WHERE id = p_org;
  RETURN format('%s-%s-%s-%s', p_type, v_code, p_year, lpad(v_val::TEXT, 6, '0'));
END $$;

-- Journal d'audit append-only (RG-03), partitionnable par mois en production.
CREATE TABLE audit_logs (
  id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organization_id BIGINT,
  user_id       BIGINT,
  action        TEXT NOT NULL,                                    -- INSERT, UPDATE, DELETE, LOGIN, EXPORT ...
  entity        VARCHAR(60) NOT NULL,
  entity_id     BIGINT,
  old_values    JSONB,
  new_values    JSONB,
  ip_address    INET,
  request_id    UUID,
  created_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX audit_logs_entity_idx ON audit_logs(entity, entity_id, created_at DESC);
CREATE INDEX audit_logs_user_idx ON audit_logs(user_id, created_at DESC);
CREATE TRIGGER audit_logs_immutable
  BEFORE UPDATE OR DELETE ON audit_logs
  FOR EACH ROW EXECUTE FUNCTION forbid_update_delete();

CREATE FUNCTION audit_row() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
  v_old JSONB := CASE WHEN TG_OP IN ('UPDATE','DELETE') THEN to_jsonb(OLD) END;
  v_new JSONB := CASE WHEN TG_OP IN ('INSERT','UPDATE') THEN to_jsonb(NEW) END;
  v_row JSONB := COALESCE(v_new, v_old);
BEGIN
  INSERT INTO audit_logs (organization_id, user_id, action, entity, entity_id, old_values, new_values, ip_address, request_id)
  VALUES (
    (v_row->>'organization_id')::BIGINT,
    current_app_user(),
    TG_OP,
    TG_TABLE_NAME,
    (v_row->>'id')::BIGINT,
    v_old,
    v_new,
    NULLIF(current_setting('app.ip', true), '')::INET,
    NULLIF(current_setting('app.request_id', true), '')::UUID
  );
  IF v_row ? 'organization_id' AND v_row ? 'id' THEN
    INSERT INTO change_feed (organization_id, entity, entity_id, op)
    VALUES ((v_row->>'organization_id')::BIGINT, TG_TABLE_NAME, (v_row->>'id')::BIGINT, left(TG_OP, 1));
  END IF;
  RETURN NULL;
END $$;

DO $$
DECLARE t TEXT;
BEGIN
  FOREACH t IN ARRAY ARRAY[
    'organizations','sites','warehouses','users','user_role_scopes','products','stock_lots',
    'stock_balances','stock_movements','stock_reservations','inventories','transfers',
    'logistics_requests','request_items','purchase_requests','purchase_orders','deliveries',
    'assets','asset_assignments','asset_disposals','vehicles','missions','fuel_records',
    'maintenance_tickets','emergency_operations','approvals','workflow_definitions','workflow_steps',
    'organization_modules','it_assets','software_licenses','license_assignments','it_contracts',
    'it_contract_assets']
  LOOP
    EXECUTE format('CREATE TRIGGER %I_audit AFTER INSERT OR UPDATE OR DELETE ON %I FOR EACH ROW EXECUTE FUNCTION audit_row()', t, t);
  END LOOP;
END $$;

DO $$
DECLARE t TEXT;
BEGIN
  FOREACH t IN ARRAY ARRAY['organizations','sites','warehouses','users','products','stock_lots',
    'it_assets','software_licenses','it_contracts']
  LOOP
    EXECUTE format('CREATE TRIGGER %I_touch BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION touch_updated_at()', t, t);
  END LOOP;
END $$;

-- ---------------------------------------------------------------------
-- 13. Vues de lecture
-- ---------------------------------------------------------------------

-- Disponible par lot (RG-10, RG-13) : un lot non libéré ou expiré n'est pas disponible.
CREATE VIEW v_stock_by_lot AS
SELECT b.id AS balance_id, b.organization_id, b.warehouse_id, b.product_id, b.lot_id,
       l.lot_number, l.expiry_date, l.status AS lot_status,
       b.qty_physical, b.qty_reserved, b.qty_blocked,
       CASE WHEN l.status = 'LIBERE' AND (l.expiry_date IS NULL OR l.expiry_date >= CURRENT_DATE)
            THEN b.qty_physical - b.qty_reserved - b.qty_blocked ELSE 0 END AS qty_available,
       b.avg_unit_cost, b.version
  FROM stock_balances b
  JOIN stock_lots l ON l.id = b.lot_id;

CREATE VIEW v_stock_by_product AS
SELECT organization_id, warehouse_id, product_id,
       SUM(qty_physical)  AS qty_physical,
       SUM(qty_reserved)  AS qty_reserved,
       SUM(qty_available) AS qty_available,
       SUM(qty_physical * avg_unit_cost) AS stock_value,
       MIN(expiry_date) FILTER (WHERE qty_available > 0) AS next_expiry
  FROM v_stock_by_lot
 GROUP BY organization_id, warehouse_id, product_id;

-- Alertes de stock (RG-18), lues par le job d'alertes et le tableau de bord.
CREATE VIEW v_stock_alerts AS
SELECT p.organization_id, p.warehouse_id, p.product_id,
       CASE WHEN p.qty_available <= 0 THEN 'CRITIQUE'
            WHEN p.qty_available <= t.min_qty THEN 'ATTENTION' END AS level,
       'SEUIL' AS alert_type, p.qty_available, t.min_qty, NULL::DATE AS expiry_date
  FROM v_stock_by_product p
  JOIN stock_thresholds t ON t.warehouse_id = p.warehouse_id AND t.product_id = p.product_id
 WHERE p.qty_available <= t.min_qty
UNION ALL
SELECT s.organization_id, s.warehouse_id, s.product_id, 'ATTENTION', 'PEREMPTION',
       s.qty_physical, NULL, s.expiry_date
  FROM v_stock_by_lot s
  LEFT JOIN stock_thresholds t ON t.warehouse_id = s.warehouse_id AND t.product_id = s.product_id
 WHERE s.qty_physical > 0 AND s.lot_status = 'LIBERE'
   AND s.expiry_date IS NOT NULL
   AND s.expiry_date < CURRENT_DATE + COALESCE(t.expiry_alert_days, 90);

-- Entrepôts actifs de toutes les organisations, pour choisir la destination
-- d'un transfert (INSP <-> COUSP). Vue du propriétaire : hors RLS.
CREATE VIEW v_transfer_warehouses AS
SELECT w.id, w.code, w.name, w.organization_id, o.code AS organization_code, w.site_id
  FROM warehouses w
  JOIN organizations o ON o.id = w.organization_id
  JOIN sites s ON s.id = w.site_id
 WHERE w.is_active AND s.is_active AND o.is_active;

-- ---------------------------------------------------------------------
-- 14. Fonctions métier de référence (cf. docs/05-algorithmes.md)
-- ---------------------------------------------------------------------

-- Lots candidats FEFO pour un produit dans un entrepôt, à une date de
-- livraison prévue, en respectant la durée de vie résiduelle minimale.
CREATE FUNCTION fefo_candidates(p_product BIGINT, p_warehouse BIGINT, p_delivery_date DATE DEFAULT CURRENT_DATE)
RETURNS TABLE (balance_id BIGINT, lot_id BIGINT, lot_number VARCHAR, expiry_date DATE, qty_available NUMERIC)
LANGUAGE sql STABLE AS $$
  SELECT v.balance_id, v.lot_id, v.lot_number, v.expiry_date, v.qty_available
    FROM v_stock_by_lot v
    JOIN products p ON p.id = v.product_id
   WHERE v.product_id = p_product
     AND v.warehouse_id = p_warehouse
     AND v.qty_available > 0
     AND (v.expiry_date IS NULL OR v.expiry_date >= p_delivery_date + p.min_shelf_life_days)
   ORDER BY v.expiry_date ASC NULLS LAST, v.lot_id ASC
$$;

-- Réservation FEFO transactionnelle d'une ligne de demande.
-- Verrouille les soldes dans un ordre déterministe (lot_id) pour éviter les
-- interblocages, réserve lot par lot, et échoue entièrement si la quantité
-- n'est pas couverte (l'appelant enveloppe toute la demande dans la même
-- transaction : tout ou rien, RG-21).
CREATE FUNCTION reserve_fefo(
  p_request_item BIGINT,
  p_warehouse    BIGINT,
  p_qty          NUMERIC,
  p_user         BIGINT,
  p_ttl          INTERVAL DEFAULT INTERVAL '7 days',
  p_priority     SMALLINT DEFAULT 5,
  p_delivery_date DATE DEFAULT CURRENT_DATE
) RETURNS NUMERIC
LANGUAGE plpgsql AS $$
DECLARE
  v_item      request_items%ROWTYPE;
  v_org       BIGINT;
  v_remaining NUMERIC := p_qty;
  v_take      NUMERIC;
  r           RECORD;
BEGIN
  IF p_qty <= 0 THEN
    RAISE EXCEPTION 'Quantité invalide : %', p_qty USING ERRCODE = '22023';
  END IF;

  SELECT * INTO v_item FROM request_items WHERE id = p_request_item FOR UPDATE;
  SELECT organization_id INTO v_org FROM warehouses WHERE id = p_warehouse;

  -- 1. Verrouillage des soldes candidats, ordre stable par lot_id.
  PERFORM 1 FROM stock_balances b
   WHERE b.warehouse_id = p_warehouse AND b.product_id = v_item.product_id
   ORDER BY b.lot_id
   FOR UPDATE;

  -- 2. Allocation FEFO sur les soldes verrouillés (lecture à jour).
  FOR r IN SELECT * FROM fefo_candidates(v_item.product_id, p_warehouse, p_delivery_date) LOOP
    EXIT WHEN v_remaining <= 0;
    v_take := LEAST(r.qty_available, v_remaining);
    INSERT INTO stock_reservations (organization_id, balance_id, request_item_id, quantity, priority, expires_at, created_by)
    VALUES (v_org, r.balance_id, p_request_item, v_take, p_priority, now() + p_ttl, p_user);
    v_remaining := v_remaining - v_take;
  END LOOP;

  IF v_remaining > 0 THEN
    RAISE EXCEPTION 'STOCK_INSUFFISANT produit % entrepôt % : manque %', v_item.product_id, p_warehouse, v_remaining
      USING ERRCODE = 'P0002';
  END IF;

  UPDATE request_items
     SET qty_reserved = qty_reserved + p_qty,
         source_warehouse_id = p_warehouse
   WHERE id = p_request_item;
  RETURN p_qty;
END $$;

-- Expiration des réservations non prélevées (RG-22), appelée par un job.
CREATE FUNCTION expire_reservations() RETURNS INTEGER
LANGUAGE plpgsql AS $$
DECLARE v_count INTEGER;
BEGIN
  WITH expired AS (
    UPDATE stock_reservations SET status = 'EXPIREE'
     WHERE status = 'ACTIVE' AND expires_at < now()
    RETURNING request_item_id, quantity
  ), per_item AS (
    SELECT request_item_id, SUM(quantity) AS q FROM expired GROUP BY request_item_id
  )
  UPDATE request_items ri SET qty_reserved = ri.qty_reserved - per_item.q
    FROM per_item WHERE ri.id = per_item.request_item_id;
  GET DIAGNOSTICS v_count = ROW_COUNT;
  RETURN v_count;
END $$;

-- Passage nocturne des lots expirés (RG-15).
CREATE FUNCTION expire_lots() RETURNS INTEGER
LANGUAGE plpgsql AS $$
DECLARE v_count INTEGER;
BEGIN
  UPDATE stock_lots SET status = 'EXPIRE'
   WHERE status IN ('LIBERE','BLOQUE','QUARANTAINE')
     AND expiry_date IS NOT NULL AND expiry_date < CURRENT_DATE;
  GET DIAGNOSTICS v_count = ROW_COUNT;
  RETURN v_count;
END $$;

-- Organisations accessibles à un utilisateur d'après ses rôles × périmètres
-- en cours de validité (RG-01). SECURITY DEFINER : elle calcule app.org_ids
-- avant que la RLS ne s'applique, et ne renvoie que des identifiants.
CREATE FUNCTION user_org_ids(p_user_id BIGINT) RETURNS BIGINT[]
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = sigls, pg_temp AS $$
  SELECT COALESCE(array_agg(DISTINCT org_id ORDER BY org_id), '{}')
  FROM (
    SELECT o.id AS org_id
      FROM user_role_scopes s JOIN organizations o ON o.is_active
     WHERE s.user_id = p_user_id AND s.scope_type = 'PLATEFORME'
       AND s.valid_from <= CURRENT_DATE AND (s.valid_to IS NULL OR s.valid_to >= CURRENT_DATE)
    UNION
    SELECT CASE s.scope_type
             WHEN 'ORGANISATION' THEN s.scope_id
             WHEN 'SITE'         THEN (SELECT organization_id FROM sites WHERE id = s.scope_id)
             WHEN 'ENTREPOT'     THEN (SELECT organization_id FROM warehouses WHERE id = s.scope_id)
             WHEN 'DIRECTION'    THEN (SELECT organization_id FROM departments WHERE id = s.scope_id)
             WHEN 'PROVINCE'     THEN u.organization_id
           END
      FROM user_role_scopes s JOIN users u ON u.id = s.user_id
     WHERE s.user_id = p_user_id AND s.scope_type <> 'PLATEFORME' AND u.status = 'ACTIF'
       AND s.valid_from <= CURRENT_DATE AND (s.valid_to IS NULL OR s.valid_to >= CURRENT_DATE)
  ) t
  WHERE org_id IS NOT NULL
$$;

-- ---------------------------------------------------------------------
-- 15. Row Level Security (défense en profondeur, cf. 02-architecture §2.3)
-- ---------------------------------------------------------------------
-- Le rôle applicatif sigls_app n'est pas propriétaire des tables : les
-- politiques s'appliquent donc à lui. Les migrations tournent avec le
-- rôle propriétaire.

DO $$
DECLARE t TEXT;
BEGIN
  FOREACH t IN ARRAY ARRAY[
    'sites','warehouses','stock_balances','stock_movements','stock_reservations','inventories',
    'transfers','logistics_requests','purchase_requests','purchase_orders','deliveries','assets',
    'vehicles','missions','fuel_records','maintenance_tickets','emergency_operations','attachments',
    'it_assets','software_licenses','it_contracts']
  LOOP
    EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
    EXECUTE format('CREATE POLICY %I_org_isolation ON %I USING (organization_id = ANY (current_org_ids())) WITH CHECK (organization_id = ANY (current_org_ids()))', t, t);
  END LOOP;
END $$;

-- Un transfert entre organisations est visible de l'expéditeur et du destinataire (RG-16).
DROP POLICY transfers_org_isolation ON transfers;
CREATE POLICY transfers_org_isolation ON transfers
  USING (organization_id = ANY (current_org_ids()) OR dest_organization_id = ANY (current_org_ids()))
  WITH CHECK (organization_id = ANY (current_org_ids()) OR dest_organization_id = ANY (current_org_ids()));

-- ---------------------------------------------------------------------
-- 16. Données de référence minimales
-- ---------------------------------------------------------------------

INSERT INTO modules (code, name) VALUES
  ('SOC','{"fr":"Socle","en":"Core"}'), ('REF','{"fr":"Référentiel","en":"Master data"}'),
  ('STK','{"fr":"Stocks","en":"Inventory"}'), ('DEM','{"fr":"Demandes logistiques","en":"Logistics requests"}'),
  ('ACH','{"fr":"Approvisionnement","en":"Procurement"}'), ('PAT','{"fr":"Patrimoine","en":"Assets"}'),
  ('FLT','{"fr":"Parc automobile","en":"Fleet"}'), ('MNT','{"fr":"Maintenance","en":"Maintenance"}'),
  ('URG','{"fr":"Urgences COUSP","en":"PHEOC emergencies"}'), ('BI','{"fr":"Tableaux de bord","en":"Dashboards"}'),
  ('INF','{"fr":"Parc informatique","en":"IT assets"}');

INSERT INTO roles (code, name, is_system) VALUES
  ('ADMIN','{"fr":"Administrateur système","en":"System administrator"}',TRUE),
  ('DG','{"fr":"Directeur général","en":"Director general"}',TRUE),
  ('COORD_COUSP','{"fr":"Coordonnateur COUSP","en":"PHEOC coordinator"}',TRUE),
  ('RESP_LOG','{"fr":"Responsable logistique","en":"Logistics manager"}',TRUE),
  ('GEST_STOCK','{"fr":"Gestionnaire de stock","en":"Stock keeper"}',TRUE),
  ('RESP_ENTREPOT','{"fr":"Responsable d''entrepôt","en":"Warehouse manager"}',TRUE),
  ('AGENT_LOG','{"fr":"Agent logistique","en":"Logistics officer"}',TRUE),
  ('RESP_FIN','{"fr":"Responsable financier","en":"Finance manager"}',TRUE),
  ('AUDITEUR','{"fr":"Auditeur","en":"Auditor"}',TRUE),
  ('CHEF_SERVICE','{"fr":"Chef de service","en":"Head of department"}',TRUE),
  ('DEMANDEUR','{"fr":"Demandeur","en":"Requester"}',TRUE),
  ('TECHNICIEN','{"fr":"Technicien","en":"Technician"}',TRUE),
  ('CHAUFFEUR','{"fr":"Chauffeur","en":"Driver"}',TRUE),
  ('RESP_INFO','{"fr":"Responsable informatique","en":"IT manager"}',TRUE);

INSERT INTO units (code, name) VALUES
  ('PCE','{"fr":"Pièce","en":"Piece"}'), ('BTE','{"fr":"Boîte","en":"Box"}'),
  ('CRT','{"fr":"Carton","en":"Carton"}'), ('FL','{"fr":"Flacon","en":"Vial"}'),
  ('L','{"fr":"Litre","en":"Litre"}'), ('KG','{"fr":"Kilogramme","en":"Kilogram"}'),
  ('PAQ','{"fr":"Paquet","en":"Pack"}'), ('KIT','{"fr":"Kit","en":"Kit"}'), ('RAM','{"fr":"Rame","en":"Ream"}');

COMMIT;
