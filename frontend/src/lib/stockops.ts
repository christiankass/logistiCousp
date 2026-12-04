// Inventaires (/stock/inventories) et transferts (/stock/transfers).

import { apiGet, apiSend, type Ctx } from "./client";
import { query } from "./stock";

export const INVENTORY_TYPES = ["COMPLET", "TOURNANT", "CIBLE"] as const;
export type InventoryType = (typeof INVENTORY_TYPES)[number];
export const INVENTORY_STATUSES = ["OUVERT", "COMPTAGE", "A_VALIDER", "VALIDE", "ANNULE"] as const;
export type InventoryStatus = (typeof INVENTORY_STATUSES)[number];

type WarehouseRef = { id: number; code: string; name: string };

export type InventorySummary = {
  id: number; number: string; status: InventoryStatus; inventory_type: InventoryType; warehouse: WarehouseRef;
  created_by: string; started_at: string; closed_at: string | null;
};
export type InventoryLine = {
  id: number; product: { id: number; code: string; name: string; unit_code: string }; lot_number: string; expiry_date: string | null;
  qty_theoretical: number; qty_counted: number | null; variance: number | null; variance_value: number | null; unit_cost: number | null;
  variance_reason: string | null; counted_by: string | null; counted_at: string | null;
};
export type InventoryDetail = InventorySummary & {
  notes: string | null; status_reason: string | null; submitted_at: string | null; validated_by: string | null; warehouse_frozen: boolean;
  totals: { lines: number; counted: number; with_variance: number; value: number; abs_value: number };
  finance_threshold: number; lines: InventoryLine[];
  can: { count: boolean; submit: boolean; validate: boolean; cancel: boolean; finance: boolean };
  validation_blocked: boolean;
};
export type InventoryOptions = {
  warehouses: (WarehouseRef & { is_frozen: boolean; open_inventory: string | null })[];
  products: { warehouse_id: number; id: number; code: string; name: string; unit_code: string }[];
  finance_threshold: number;
};

export const TRANSFER_STATUSES = ["BROUILLON", "A_VALIDER", "VALIDE", "EXPEDIE", "RECU", "RECU_AVEC_ECART", "ANNULE"] as const;
export type TransferStatus = (typeof TRANSFER_STATUSES)[number];
export const TRANSFER_VIEWS = ["all", "outgoing", "incoming", "to_validate", "late"] as const;
export type TransferView = (typeof TRANSFER_VIEWS)[number];
type TransferWarehouse = WarehouseRef & { organization_code: string };

export type TransferSummary = {
  id: number; number: string; status: TransferStatus; source: TransferWarehouse; destination: TransferWarehouse; created_by: string;
  created_at: string; shipped_at: string | null; received_at: string | null; lines_count: number; late: boolean;
};
export type TransferLine = {
  id: number; product: { code: string; name: string; unit_code: string }; lot_number: string; expiry_date: string | null;
  qty_shipped: number; qty_received: number | null; discrepancy_reason: string | null; unit_cost: number | null;
};
export type TransferDetail = TransferSummary & {
  notes: string | null; status_reason: string | null; validated_by: string | null; shipped_by: string | null; received_by: string | null;
  lines: TransferLine[];
  can: { submit: boolean; validate: boolean; ship: boolean; receive: boolean; cancel: boolean };
  validation_blocked: boolean;
};

const inv = (id: number) => `/stock/inventories/${id}`;
const trf = (id: number) => `/stock/transfers/${id}`;

export const inventoryApi = {
  list: (ctx: Ctx, params: { status?: string } = {}) => apiGet<{ data: InventorySummary[]; can: { open: boolean } }>(ctx, `/stock/inventories${query(params)}`),
  options: (ctx: Ctx) => apiGet<{ data: InventoryOptions }>(ctx, "/stock/inventories/options").then((r) => r.data),
  get: (ctx: Ctx, id: number) => apiGet<{ data: InventoryDetail }>(ctx, inv(id)).then((r) => r.data),
  open: (ctx: Ctx, body: { warehouse_id: number; inventory_type: InventoryType; product_ids?: number[]; notes?: string }) =>
    apiSend<InventoryDetail>(ctx, "POST", "/stock/inventories", body, true),
  count: (ctx: Ctx, id: number, lines: { line_id: number; qty_counted: number | null; variance_reason?: string | null }[]) =>
    apiSend<InventoryDetail>(ctx, "PATCH", `${inv(id)}/counts`, { lines }),
  submit: (ctx: Ctx, id: number) => apiSend<InventoryDetail>(ctx, "POST", `${inv(id)}/submit`, null),
  validate: (ctx: Ctx, id: number, decision: "APPROUVE" | "RENVOYE", comment?: string) =>
    apiSend<InventoryDetail>(ctx, "POST", `${inv(id)}/validate`, { decision, comment }),
  cancel: (ctx: Ctx, id: number, reason: string) => apiSend<InventoryDetail>(ctx, "POST", `${inv(id)}/cancel`, { reason }),
};

export const transferApi = {
  list: (ctx: Ctx, params: { view?: TransferView; status?: string } = {}) =>
    apiGet<{ data: TransferSummary[]; can: { create: boolean }; late_days: number }>(ctx, `/stock/transfers${query(params)}`),
  options: (ctx: Ctx) => apiGet<{ data: { sources: TransferWarehouse[]; destinations: TransferWarehouse[] } }>(ctx, "/stock/transfers/options").then((r) => r.data),
  get: (ctx: Ctx, id: number) => apiGet<{ data: TransferDetail }>(ctx, trf(id)).then((r) => r.data),
  create: (ctx: Ctx, body: { source_warehouse_id: number; dest_warehouse_id: number; notes?: string; submit: boolean; lines: { product_id: number; quantity: number }[] }) =>
    apiSend<TransferDetail>(ctx, "POST", "/stock/transfers", body, true),
  submit: (ctx: Ctx, id: number) => apiSend<TransferDetail>(ctx, "POST", `${trf(id)}/submit`, null),
  validate: (ctx: Ctx, id: number, decision: "APPROUVE" | "REJETE", comment?: string) =>
    apiSend<TransferDetail>(ctx, "POST", `${trf(id)}/validate`, { decision, comment }),
  ship: (ctx: Ctx, id: number) => apiSend<TransferDetail>(ctx, "POST", `${trf(id)}/ship`, null, true),
  receive: (ctx: Ctx, id: number, lines: { line_id: number; qty_received: number; discrepancy_reason?: string }[]) =>
    apiSend<TransferDetail>(ctx, "POST", `${trf(id)}/receive`, { lines }, true),
  cancel: (ctx: Ctx, id: number, reason: string) => apiSend<TransferDetail>(ctx, "POST", `${trf(id)}/cancel`, { reason }),
};
