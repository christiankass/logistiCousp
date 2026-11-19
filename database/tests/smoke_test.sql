-- Tests de fumée du schéma SIGLS : chaque bloc vérifie une règle de gestion.
-- Exécution : psql -v ON_ERROR_STOP=1 -f database/schema.sql -f database/tests/smoke_test.sql
-- Tout se déroule dans une transaction annulée à la fin.

BEGIN;
SET search_path = sigls, public;
SET client_min_messages = notice;

-- Jeu de données minimal -----------------------------------------------
INSERT INTO organizations (code, name, org_type) VALUES ('INSP','Institut National de Santé Publique','INSP');
INSERT INTO provinces (code, name) VALUES ('KN','Kinshasa');
INSERT INTO sites (organization_id, province_id, code, name, site_type) VALUES (1, 1, 'KIN-SIEGE', 'Siège Kinshasa', 'SIEGE');
INSERT INTO departments (organization_id, site_id, code, name) VALUES (1, 1, 'LAB', 'Laboratoire national');
INSERT INTO warehouses (organization_id, site_id, code, name, warehouse_type) VALUES (1, 1, 'WH-KIN', 'Entrepôt central Kinshasa', 'CENTRAL');
INSERT INTO users (organization_id, department_id, full_name, email, password_hash)
VALUES (1, 1, 'Gestionnaire test', 'gest@example.org', 'x'), (1, 1, 'Demandeur test', 'dem@example.org', 'x');
INSERT INTO categories (code, name, kind) VALUES ('EPI', '{"fr":"Équipements de protection","en":"Personal protective equipment"}', 'EPI');
INSERT INTO products (code, name, category_id, unit_code, is_perishable, is_lot_tracked, min_shelf_life_days)
VALUES ('GANT-NIT-M', '{"fr":"Gants nitrile taille M","en":"Nitrile gloves size M"}', 1, 'BTE', TRUE, TRUE, 10);
INSERT INTO stock_lots (product_id, lot_number, expiry_date) VALUES
  (1, 'LOT-A', CURRENT_DATE + 300),
  (1, 'LOT-B', CURRENT_DATE + 60),
  (1, 'LOT-C', CURRENT_DATE + 5),     -- sous la durée de vie résiduelle minimale (10 j)
  (1, 'LOT-X', CURRENT_DATE - 1);     -- déjà expiré

SELECT set_config('app.user_id', '1', true);

INSERT INTO stock_movements (organization_id, warehouse_id, product_id, lot_id, movement_type, direction, quantity, unit_cost, performed_by)
VALUES (1,1,1,1,'RECEPTION',1,100,2.00,1), (1,1,1,2,'RECEPTION',1,50,2.50,1),
       (1,1,1,3,'RECEPTION',1,40,2.50,1), (1,1,1,4,'RECEPTION',1,30,2.50,1);

DO $$ BEGIN
  ASSERT (SELECT SUM(qty_physical) FROM stock_balances) = 220, 'les réceptions alimentent les soldes';
  RAISE NOTICE 'OK  réception -> soldes par lot';
END $$;

-- RG-15 : lots expirés
DO $$ BEGIN
  ASSERT expire_lots() = 1, 'un lot expiré attendu';
  ASSERT (SELECT status FROM stock_lots WHERE lot_number = 'LOT-X') = 'EXPIRE';
  RAISE NOTICE 'OK  RG-15 lot expiré bloqué';
END $$;

-- RG-13 : FEFO exclut expiré et durée de vie résiduelle insuffisante
DO $$ BEGIN
  ASSERT (SELECT array_agg(lot_number ORDER BY expiry_date) FROM fefo_candidates(1, 1)) = ARRAY['LOT-B','LOT-A']::VARCHAR[],
    'FEFO doit proposer LOT-B puis LOT-A';
  RAISE NOTICE 'OK  RG-13 FEFO : LOT-B puis LOT-A, LOT-C et LOT-X exclus';
END $$;

-- RG-21 : réservation FEFO transactionnelle
INSERT INTO logistics_requests (organization_id, number, requester_id, department_id, destination_site_id)
VALUES (1, next_document_number(1, 'DEM'), 2, 1, 1);
INSERT INTO request_items (request_id, product_id, qty_requested) VALUES (1, 1, 70);

DO $$ BEGIN
  PERFORM reserve_fefo(1, 1, 70, 1);
  ASSERT (SELECT qty_reserved FROM stock_balances WHERE lot_id = 2) = 50, 'LOT-B entièrement réservé';
  ASSERT (SELECT qty_reserved FROM stock_balances WHERE lot_id = 1) = 20, 'LOT-A complète';
  ASSERT (SELECT qty_reserved FROM request_items WHERE id = 1) = 70;
  RAISE NOTICE 'OK  RG-21 réservation 70 = 50 (LOT-B) + 20 (LOT-A)';
END $$;

-- Sur-réservation : échec total, aucune réservation partielle
INSERT INTO logistics_requests (organization_id, number, requester_id, department_id, destination_site_id)
VALUES (1, next_document_number(1, 'DEM'), 2, 1, 1);
INSERT INTO request_items (request_id, product_id, qty_requested) VALUES (2, 1, 100);

DO $$
DECLARE v_before NUMERIC;
BEGIN
  SELECT SUM(qty_reserved) INTO v_before FROM stock_balances;
  BEGIN
    PERFORM reserve_fefo(2, 1, 100, 1);   -- disponible = 80
    RAISE EXCEPTION 'aurait dû échouer';
  EXCEPTION WHEN SQLSTATE 'P0002' THEN NULL;
  END;
  ASSERT (SELECT SUM(qty_reserved) FROM stock_balances) = v_before, 'aucune réservation partielle';
  RAISE NOTICE 'OK  RG-21 sur-réservation refusée sans réservation partielle';
END $$;

-- RG-10 / RG-14 : une sortie directe ne peut pas entamer le stock réservé
DO $$ BEGIN
  BEGIN
    INSERT INTO stock_movements (organization_id, warehouse_id, product_id, lot_id, movement_type, direction, quantity, performed_by)
    VALUES (1,1,1,2,'SORTIE_DEMANDE',-1,1,1);   -- LOT-B : 50 physiques, 50 réservés
    RAISE EXCEPTION 'aurait dû échouer';
  EXCEPTION WHEN check_violation THEN NULL;
  END;
  RAISE NOTICE 'OK  RG-10 sortie refusée sur stock réservé';
END $$;

-- Sortie d'un lot expiré refusée
DO $$ BEGIN
  BEGIN
    INSERT INTO stock_movements (organization_id, warehouse_id, product_id, lot_id, movement_type, direction, quantity, performed_by)
    VALUES (1,1,1,4,'SORTIE_DEMANDE',-1,1,1);
    RAISE EXCEPTION 'aurait dû échouer';
  EXCEPTION WHEN raise_exception THEN
    IF SQLERRM NOT LIKE '%statut EXPIRE%' THEN RAISE; END IF;
  END;
  RAISE NOTICE 'OK  RG-13 sortie d''un lot expiré refusée';
END $$;

-- Expédition : consommation des réservations puis sortie physique
DO $$
DECLARE r RECORD;
BEGIN
  FOR r IN SELECT res.id, res.quantity, b.lot_id FROM stock_reservations res JOIN stock_balances b ON b.id = res.balance_id
            WHERE res.request_item_id = 1 AND res.status = 'ACTIVE' LOOP
    UPDATE stock_reservations SET status = 'CONSOMMEE' WHERE id = r.id;
    INSERT INTO stock_movements (organization_id, warehouse_id, product_id, lot_id, movement_type, direction, quantity, source_type, source_id, performed_by)
    VALUES (1, 1, 1, r.lot_id, 'SORTIE_DEMANDE', -1, r.quantity, 'REQUEST_ITEM', 1, 1);
  END LOOP;
  ASSERT (SELECT qty_physical FROM stock_balances WHERE lot_id = 2) = 0;
  ASSERT (SELECT qty_physical FROM stock_balances WHERE lot_id = 1) = 80;
  ASSERT (SELECT SUM(qty_reserved) FROM stock_balances) = 0;
  RAISE NOTICE 'OK  RG-23 expédition : réservations consommées, stock décrémenté';
END $$;

-- RG-11 : immuabilité et annulation
DO $$ BEGIN
  BEGIN
    UPDATE stock_movements SET quantity = 1 WHERE id = 1;
    RAISE EXCEPTION 'aurait dû échouer';
  EXCEPTION WHEN SQLSTATE 'P0001' THEN NULL;
  END;
  BEGIN
    DELETE FROM stock_movements WHERE id = 1;
    RAISE EXCEPTION 'aurait dû échouer';
  EXCEPTION WHEN SQLSTATE 'P0001' THEN NULL;
  END;
  INSERT INTO stock_movements (organization_id, warehouse_id, product_id, lot_id, movement_type, direction, quantity, reversal_of_id, reason, performed_by)
  VALUES (1,1,1,3,'ANNULATION',-1,40,3,'Saisie en double',1);
  ASSERT (SELECT qty_physical FROM stock_balances WHERE lot_id = 3) = 0;
  BEGIN
    INSERT INTO stock_movements (organization_id, warehouse_id, product_id, lot_id, movement_type, direction, quantity, reversal_of_id, reason, performed_by)
    VALUES (1,1,1,3,'ANNULATION',-1,40,3,'Encore',1);
    RAISE EXCEPTION 'aurait dû échouer';
  EXCEPTION WHEN unique_violation THEN NULL;
  END;
  RAISE NOTICE 'OK  RG-11 mouvements immuables, annulation unique';
END $$;

-- RG-22 : expiration des réservations
DO $$ BEGIN
  PERFORM reserve_fefo(2, 1, 30, 1, INTERVAL '-1 second');
  ASSERT expire_reservations() = 1;
  ASSERT (SELECT SUM(qty_reserved) FROM stock_balances) = 0;
  ASSERT (SELECT qty_reserved FROM request_items WHERE id = 2) = 0;
  RAISE NOTICE 'OK  RG-22 réservation expirée libérée';
END $$;

-- RG-20 : transitions de statut
DO $$ BEGIN
  BEGIN
    UPDATE logistics_requests SET status = 'LIVREE', submitted_at = now() WHERE id = 1;
    RAISE EXCEPTION 'aurait dû échouer';
  EXCEPTION WHEN raise_exception THEN
    IF SQLERRM NOT LIKE 'Transition%' THEN RAISE; END IF;
  END;
  UPDATE logistics_requests SET status = 'SOUMISE', submitted_at = now() WHERE id = 1;
  ASSERT (SELECT count(*) FROM request_status_history WHERE request_id = 1) = 1;
  RAISE NOTICE 'OK  RG-20 transitions contrôlées et historisées';
END $$;

-- RG-42 : pas de double affectation d'un véhicule
INSERT INTO vehicles (organization_id, plate_number, vehicle_type, fuel_type, home_site_id) VALUES (1, '1234AB01', '4X4', 'DIESEL', 1);
INSERT INTO drivers (organization_id, full_name, license_number, license_categories, license_valid_to) VALUES
  (1, 'Chauffeur 1', 'PC-001', 'B', CURRENT_DATE + 365), (1, 'Chauffeur 2', 'PC-002', 'B', CURRENT_DATE + 365);
INSERT INTO missions (organization_id, number, purpose, requested_by, vehicle_id, driver_id, origin_site_id, destination, planned_period, status)
VALUES (1, 'MIS-1', 'Livraison', 2, 1, 1, 1, 'Matadi', tstzrange(now(), now() + INTERVAL '2 days'), 'PLANIFIEE');
DO $$ BEGIN
  BEGIN
    INSERT INTO missions (organization_id, number, purpose, requested_by, vehicle_id, driver_id, origin_site_id, destination, planned_period, status)
    VALUES (1, 'MIS-2', 'Autre', 2, 1, 2, 1, 'Kikwit', tstzrange(now() + INTERVAL '1 day', now() + INTERVAL '3 days'), 'PLANIFIEE');
    RAISE EXCEPTION 'aurait dû échouer';
  EXCEPTION WHEN exclusion_violation THEN NULL;
  END;
  RAISE NOTICE 'OK  RG-42 chevauchement de missions refusé';
END $$;

-- RG-41 : une seule affectation active par équipement
INSERT INTO categories (code, name, kind) VALUES ('INFO', '{"fr":"Informatique","en":"IT equipment"}', 'EQUIPEMENT');
INSERT INTO assets (organization_id, inventory_number, qr_payload, category_id, designation, site_id)
VALUES (1, 'INSP-KIN-INFO-2026-00001', 'sigls:asset:INSP-KIN-INFO-2026-00001', 2, 'Ordinateur portable', 1);
INSERT INTO asset_assignments (asset_id, assignee_user_id, site_id, document_number, assigned_by) VALUES (1, 2, 1, 'BA-1', 1);
DO $$ BEGIN
  BEGIN
    INSERT INTO asset_assignments (asset_id, assignee_user_id, site_id, document_number, assigned_by) VALUES (1, 1, 1, 'BA-2', 1);
    RAISE EXCEPTION 'aurait dû échouer';
  EXCEPTION WHEN unique_violation THEN NULL;
  END;
  RAISE NOTICE 'OK  RG-41 affectation active unique';
END $$;

-- RG-03 : audit
DO $$ BEGIN
  ASSERT (SELECT count(*) FROM audit_logs WHERE entity = 'stock_movements') = 7;
  ASSERT (SELECT count(*) FROM audit_logs WHERE user_id = 1) > 0;
  RAISE NOTICE 'OK  RG-03 audit alimenté (% lignes)', (SELECT count(*) FROM audit_logs);
END $$;

-- Bilinguisme : les deux langues sont obligatoires
DO $$ BEGIN
  BEGIN
    INSERT INTO products (code, name, category_id, unit_code) VALUES ('MASQ-FFP2', '{"fr":"Masque FFP2"}', 1, 'BTE');
    RAISE EXCEPTION 'aurait dû échouer';
  EXCEPTION WHEN check_violation THEN NULL;
  END;
  ASSERT (SELECT label(name, 'en') FROM products WHERE code = 'GANT-NIT-M') = 'Nitrile gloves size M';
  ASSERT (SELECT label(name, 'fr') FROM units WHERE code = 'BTE') = 'Boîte';
  RAISE NOTICE 'OK  bilinguisme FR/EN exigé sur les libellés';
END $$;

-- Numérotation
DO $$ BEGIN
  ASSERT (SELECT number FROM logistics_requests WHERE id = 2) = format('DEM-INSP-%s-000002', EXTRACT(YEAR FROM now()));
  RAISE NOTICE 'OK  numérotation séquentielle DEM-INSP-AAAA-NNNNNN';
END $$;

ROLLBACK;
