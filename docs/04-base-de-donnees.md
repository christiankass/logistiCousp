# 4. Base de données PostgreSQL

Le schéma de référence est dans [`database/schema.sql`](../database/schema.sql) : 68 tables et vues dans le schéma `sigls`, avec les clés étrangères, les contraintes métier, les index, les triggers et les fonctions FEFO. Il s'exécute tel quel sur PostgreSQL 16 et il est vérifié par [`database/tests/smoke_test.sql`](../database/tests/smoke_test.sql), qui contrôle 16 règles de gestion.

```bash
createdb sigls
psql -d sigls -v ON_ERROR_STOP=1 -f database/schema.sql -f database/tests/smoke_test.sql
```

En développement, ce fichier sert de cible : les migrations Laravel devront produire exactement ce schéma. On pourra comparer les deux avec `pg_dump --schema-only`.

## 4.1 Conventions

| Sujet | Règle |
| --- | --- |
| Clés | `BIGINT GENERATED ALWAYS AS IDENTITY` ; UUID uniquement pour les identifiants générés hors ligne (`client_op_id`, `devices.id`) |
| Dates | `TIMESTAMPTZ`, stockées en UTC et affichées dans le fuseau du site (`sites.timezone`) |
| Quantités et montants | `NUMERIC(14,3)` pour les quantités, `NUMERIC(16,2)` pour les montants, avec une devise explicite (`USD` ou `CDF`) |
| Énumérations | `TEXT` + `CHECK`, plus simples à faire évoluer dans les migrations |
| Cloisonnement | `organization_id` sur chaque table métier, avec une politique RLS `*_org_isolation` |
| Historique | Les tables d'événements (`stock_movements`, `request_status_history`, `asset_events`, `audit_logs`) sont en ajout seul, garanti par le trigger `forbid_update_delete` |
| Langues | Libellés de référentiel en JSONB `{"fr": …, "en": …}` ; un CHECK exige les deux langues ; la fonction `label(name, locale)` lit un libellé avec repli sur le français ; index trigramme par langue sur `products.name`. Les notifications stockent `template_key` et `params`, rendus dans la langue du destinataire |
| Numérotation | `next_document_number(org, type)` produit par exemple `DEM-INSP-2026-000123`, sans trou, par organisation, type et année |

## 4.2 Vue d'ensemble des domaines

```mermaid
erDiagram
    ORGANIZATIONS ||--o{ SITES : possede
    PROVINCES ||--o{ SITES : localise
    SITES ||--o{ DEPARTMENTS : contient
    SITES ||--o{ WAREHOUSES : contient
    ORGANIZATIONS ||--o{ ORGANIZATION_MODULES : active
    USERS ||--o{ USER_ROLE_SCOPES : recoit
    ROLES ||--o{ USER_ROLE_SCOPES : attribue
    ROLES ||--o{ ROLE_PERMISSIONS : regroupe
    CATEGORIES ||--o{ PRODUCTS : classe
    PRODUCTS ||--o{ STOCK_LOTS : comporte
    WAREHOUSES ||--o{ STOCK_BALANCES : tient
    STOCK_LOTS ||--o{ STOCK_BALANCES : detaille
    STOCK_BALANCES ||--o{ STOCK_RESERVATIONS : bloque
    STOCK_LOTS ||--o{ STOCK_MOVEMENTS : trace
    WAREHOUSES ||--o{ STOCK_MOVEMENTS : trace
    LOGISTICS_REQUESTS ||--o{ REQUEST_ITEMS : contient
    REQUEST_ITEMS ||--o{ STOCK_RESERVATIONS : reserve
    LOGISTICS_REQUESTS ||--o{ REQUEST_STATUS_HISTORY : historise
    PURCHASE_REQUESTS ||--o{ QUOTATIONS : compare
    PURCHASE_ORDERS ||--o{ PURCHASE_ORDER_ITEMS : contient
    PURCHASE_ORDERS ||--o{ DELIVERIES : recoit
    DELIVERIES ||--o{ DELIVERY_ITEMS : contient
    ASSETS ||--o{ ASSET_ASSIGNMENTS : affecte
    ASSETS ||--o{ ASSET_EVENTS : historise
    ASSETS ||--o| VEHICLES : est
    VEHICLES ||--o{ MISSIONS : effectue
    DRIVERS ||--o{ MISSIONS : conduit
    VEHICLES ||--o{ FUEL_RECORDS : consomme
    ASSETS ||--o{ MAINTENANCE_TICKETS : concerne
    EMERGENCY_OPERATIONS ||--o{ LOGISTICS_REQUESTS : mobilise
    EMERGENCY_OPERATIONS ||--o{ MISSIONS : mobilise
    USERS ||--o{ AUDIT_LOGS : execute
```

## 4.3 Inventaire des tables

| Domaine | Tables |
| --- | --- |
| Référentiel organisationnel | `organizations`, `modules`, `organization_modules`, `provinces`, `sites`, `departments`, `warehouses` |
| Identité et accès | `users`, `roles`, `permissions`, `role_permissions`, `user_role_scopes`, `login_history`, `devices` |
| Workflow | `workflow_definitions`, `workflow_steps`, `approvals` |
| Catalogue | `units`, `categories`, `products`, `product_barcodes`, `stock_thresholds` |
| Stocks | `stock_lots`, `stock_balances`, `stock_movements`, `stock_reservations`, `inventories`, `inventory_lines`, `transfers`, `transfer_lines` |
| Demandes | `logistics_requests`, `request_items`, `request_status_history`, `request_transitions` |
| Achats | `suppliers`, `purchase_requests`, `purchase_request_items`, `quotations`, `purchase_orders`, `purchase_order_items`, `deliveries`, `delivery_items` |
| Patrimoine | `assets`, `asset_assignments`, `asset_events`, `asset_disposals` |
| Flotte | `vehicles`, `vehicle_documents`, `drivers`, `missions`, `fuel_records` |
| Maintenance | `maintenance_plans`, `maintenance_tickets`, `maintenance_parts` |
| Urgences | `emergency_operations`, `emergency_needs`, `emergency_teams`, `shipments`, `shipment_events` |
| Transverse | `attachments`, `notifications`, `sync_operations`, `change_feed`, `number_sequences`, `audit_logs` |
| Vues | `v_stock_by_lot`, `v_stock_by_product`, `v_stock_alerts` |

## 4.4 Invariants garantis par la base

| Règle | Mécanisme |
| --- | --- |
| RG-14 Pas de solde négatif | `CHECK (qty_physical >= 0)` sur `stock_balances` |
| RG-10 Pas de sur-réservation | `CHECK (qty_reserved + qty_blocked <= qty_physical)` |
| Soldes cohérents avec les mouvements | Le trigger `apply_stock_movement` met à jour le solde à chaque mouvement. L'application n'écrit jamais `qty_physical` directement |
| Réservé cohérent avec les réservations | Le trigger `apply_stock_reservation` tient `qty_reserved` à partir des réservations ACTIVE |
| RG-11 Immuabilité | Le trigger `forbid_update_delete`. L'annulation est unique (`reversal_of_id UNIQUE`), de même lot, de même quantité et de sens opposé |
| RG-13 Pas de sortie de lot expiré ou non libéré | Contrôle dans `apply_stock_movement`. Seules les destructions, les pertes et les annulations sont exemptées |
| RG-17 Entrepôt gelé | `warehouses.is_frozen` est contrôlé à chaque sortie. Un seul inventaire ouvert par entrepôt (index unique partiel) |
| RG-20 Transitions de demande | La table `request_transitions` et le trigger `check_request_transition`, qui historise aussi chaque changement |
| RG-41 Une affectation active | Index unique partiel `asset_assignments(asset_id) WHERE returned_at IS NULL` |
| RG-42 Missions sans chevauchement | `EXCLUDE USING gist (vehicle_id WITH =, planned_period WITH &&)`, et la même contrainte pour le chauffeur |
| RG-02 Séparation des tâches | `CHECK (validated_by <> created_by)` sur les inventaires, les bons de commande et les réformes |
| RG-03 Audit | Le trigger générique `audit_row` sur 26 tables, qui alimente aussi `change_feed` pour la synchronisation |

## 4.5 Variables de session positionnées par l'API

À chaque requête, Laravel ouvre une transaction et exécute :

```sql
SET LOCAL app.user_id    = '42';
SET LOCAL app.org_ids    = '1,2';         -- organisations accessibles (RLS)
SET LOCAL app.ip         = '41.243.x.x';
SET LOCAL app.request_id = '<uuid>';
SET LOCAL app.transition_reason = 'Motif saisi';   -- uniquement pour un rejet ou une annulation
```

## 4.6 Index et performance

- Les soldes se lisent par `(product_id, warehouse_id)`. Les lots FEFO se lisent par `expiry_date` (index partiel sur les lots LIBERE).
- Les mouvements se lisent par `(warehouse_id, product_id, occurred_at DESC)` pour les fiches de stock, et par `(organization_id, occurred_at DESC)` pour les rapports.
- La recherche de produits passe par un index trigramme sur `products.name`, ce qui tolère les fautes de frappe.
- Volumétrie à confirmer (hypothèse : environ 500 000 mouvements par an). Au-delà de 5 millions de lignes, `audit_logs` et `stock_movements` seront partitionnées par mois (`PARTITION BY RANGE (occurred_at)`).
- Les tableaux de bord lisent des vues matérialisées rafraîchies toutes les 15 minutes, et le réplica pour les rapports lourds.
