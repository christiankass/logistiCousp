// Appels de l'API du module Stocks (/api/v1/warehouses, /products, /stock/*).
// Chaque POST qui crée un mouvement porte une Idempotency-Key : un double clic
// ou un renvoi après coupure réseau n'enregistre l'opération qu'une fois.

import { API_URL } from "./api";
import { headers, toApiError } from "./auth";

export type Warehouse = {
  id: number;
  code: string;
  name: string;
  warehouse_type: string;
  is_cold_chain: boolean;
  is_frozen: boolean;
  is_active: boolean;
  organization: { id: number; code: string };
  site: { id: number; code: string; name: string };
  province: { id: number; code: string; name: string };
  can: { receive: boolean; issue: boolean; reverse: boolean };
};

export type Product = {
  id: number;
  code: string;
  name: string;
  name_translations?: { fr: string; en: string };
  category: { id: number; code: string; name: string };
  unit: { code: string; name: string };
  is_perishable: boolean;
  is_lot_tracked: boolean;
  requires_cold_chain: boolean;
  requires_qc: boolean;
  min_shelf_life_days: number;
  reference_price: number | null;
  currency: string;
  is_active: boolean;
  stock: { physical: number; available: number };
};

export type Ref = { id: number; code: string; name: string };
export type Category = Ref & { parent_id: number | null; kind: string };
export type Unit = { code: string; name: string };

export type Balance = {
  warehouse: Ref;
  product: Ref & { unit_code: string };
  lot?: { id: number; lot_number: string; expiry_date: string | null; status: string };
  qty_physical: number;
  qty_reserved: number;
  qty_available: number;
  min_qty: number | null;
  alert: "CRITIQUE" | "ATTENTION" | null;
  stock_value: number;
  next_expiry?: string | null;
};

export type Movement = {
  id: number;
  movement_type: string;
  direction: 1 | -1;
  quantity: number;
  unit_cost: number | null;
  reason: string | null;
  source_type: string | null;
  occurred_at: string;
  recorded_at: string;
  warehouse: Ref;
  product: Ref & { unit_code: string };
  lot: { id: number; lot_number: string; expiry_date: string | null };
  performed_by: { id: number; full_name: string };
  reversal_of_id: number | null;
  reversed_by_id: number | null;
};

export type FefoLot = { lot_id: number; lot_number: string; expiry_date: string | null; qty_available: number };

export type ReceiptLine = {
  product_id: number;
  quantity: number;
  lot_number?: string;
  expiry_date?: string;
  unit_cost?: number;
};
export type IssueLine = { product_id: number; quantity: number; lot_id?: number; fefo_deviation_reason?: string };

export const MOVEMENT_TYPES = [
  "RECEPTION", "STOCK_INITIAL", "SORTIE_DEMANDE", "SORTIE_URGENCE", "TRANSFERT_SORTIE", "TRANSFERT_ENTREE",
  "AJUSTEMENT_POSITIF", "AJUSTEMENT_NEGATIF", "PERTE", "DESTRUCTION", "RETOUR", "ANNULATION",
] as const;

type Ctx = { token: string; locale: string };

/** Paramètres de requête sans les valeurs vides. */
export function query(params: Record<string, string | number | boolean | null | undefined>): string {
  const q = new URLSearchParams();
  for (const [k, v] of Object.entries(params)) {
    if (v !== undefined && v !== null && v !== "") q.set(k, String(v));
  }
  const s = q.toString();
  return s ? `?${s}` : "";
}

async function get<T>(ctx: Ctx, path: string): Promise<T> {
  const res = await fetch(`${API_URL}/api/v1${path}`, { headers: headers(ctx.locale, ctx.token), cache: "no-store" });
  if (!res.ok) throw await toApiError(res);
  return (await res.json()) as T;
}

async function send<T>(ctx: Ctx, method: "POST" | "PATCH", path: string, body: unknown, idempotent = false): Promise<T> {
  const h = headers(ctx.locale, ctx.token);
  if (idempotent) h["Idempotency-Key"] = newKey();
  const res = await fetch(`${API_URL}/api/v1${path}`, { method, headers: h, body: JSON.stringify(body) });
  if (!res.ok) throw await toApiError(res);
  return (await res.json()) as T;
}

export function newKey(): string {
  if (typeof crypto !== "undefined" && "randomUUID" in crypto) return crypto.randomUUID();
  // Repli pour les navigateurs anciens (UUID v4).
  return "10000000-1000-4000-8000-100000000000".replace(/[018]/g, (c) =>
    (Number(c) ^ (Math.random() * 16) >> (Number(c) / 4)).toString(16),
  );
}

export const stockApi = {
  warehouses: (ctx: Ctx) => get<{ data: Warehouse[] }>(ctx, "/warehouses").then((r) => r.data),
  categories: (ctx: Ctx) => get<{ data: Category[] }>(ctx, "/categories").then((r) => r.data),
  units: (ctx: Ctx) => get<{ data: Unit[] }>(ctx, "/units").then((r) => r.data),
  products: (ctx: Ctx, params: { q?: string; active?: boolean; limit?: number; cursor?: string | null; translations?: "all" }) =>
    get<{ data: Product[]; next_cursor: string | null }>(ctx, `/products${query(params)}`),
  createProduct: (ctx: Ctx, body: Record<string, unknown>) => send<{ data: Product }>(ctx, "POST", "/products", body).then((r) => r.data),
  updateProduct: (ctx: Ctx, id: number, body: Record<string, unknown>) =>
    send<{ data: Product }>(ctx, "PATCH", `/products/${id}`, body).then((r) => r.data),
  balances: (ctx: Ctx, params: { warehouse_id?: number | ""; q?: string; by?: "product" | "lot"; product_id?: number; only_in_stock?: boolean }) =>
    get<{ data: Balance[] }>(ctx, `/stock/balances${query(params)}`).then((r) => r.data),
  movements: (ctx: Ctx, params: { warehouse_id?: number | ""; type?: string; from?: string; to?: string; product_id?: number; cursor?: string | null }) =>
    get<{ data: Movement[]; next_cursor: string | null }>(ctx, `/stock/movements${query(params)}`),
  fefo: (ctx: Ctx, productId: number, warehouseId: number) =>
    get<{ data: FefoLot[] }>(ctx, `/stock/fefo${query({ product_id: productId, warehouse_id: warehouseId })}`).then((r) => r.data),
  receive: (ctx: Ctx, body: { warehouse_id: number; movement_type: string; reason?: string; lines: ReceiptLine[] }) =>
    send<{ data: { movements: Movement[] } }>(ctx, "POST", "/stock/receipts", body, true).then((r) => r.data.movements),
  issue: (ctx: Ctx, body: { warehouse_id: number; reason: string; lines: IssueLine[] }) =>
    send<{ data: { movements: Movement[] } }>(ctx, "POST", "/stock/issues", body, true).then((r) => r.data.movements),
  reverse: (ctx: Ctx, id: number, reason: string) =>
    send<{ data: { movements: Movement[] } }>(ctx, "POST", `/stock/movements/${id}/reverse`, { reason }, true).then((r) => r.data.movements),
};
