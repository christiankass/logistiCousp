// Appels de l'API du module Approvisionnement : fournisseurs, demandes d'achat,
// offres, bons de commande et réceptions (/api/v1/suppliers, /purchase-requests,
// /purchase-orders, /deliveries). Les POST qui créent une pièce portent une
// Idempotency-Key : un double clic ne crée qu'une seule pièce.

import { API_URL } from "./api";
import { headers, toApiError } from "./auth";
import { newKey, query, type Ref } from "./stock";

export const PURCHASE_REQUEST_STATUSES = [
  "BROUILLON", "SOUMISE", "EN_VALIDATION", "APPROUVEE", "EN_CONSULTATION", "COMMANDEE", "REJETEE", "ANNULEE",
] as const;
export type PurchaseRequestStatus = (typeof PURCHASE_REQUEST_STATUSES)[number];
export const PURCHASE_ORDER_STATUSES = ["A_VALIDER", "VALIDE", "ENVOYE", "PARTIELLEMENT_RECU", "RECU", "CLOTURE", "ANNULE"] as const;
export type PurchaseOrderStatus = (typeof PURCHASE_ORDER_STATUSES)[number];
export type PurchaseRequestView = "all" | "drafts" | "to_approve" | "to_order";
export type PurchaseOrderView = "all" | "to_validate" | "to_receive";

export type Supplier = {
  id: number; code: string; name: string; rccm: string | null; id_nat: string | null; tax_number: string | null;
  email: string | null; phone: string | null; address: string | null; is_active: boolean;
};
export type SupplierInput = Partial<Omit<Supplier, "id">>;

export type PurchaseRequestSummary = {
  id: number;
  number: string;
  status: PurchaseRequestStatus;
  estimated_amount: number;
  currency: string;
  organization: { id: number; code: string };
  department: Ref | null;
  origin_request: { id: number; number: string } | null;
  created_by: { id: number; full_name: string };
  items_count: number;
  quotations_count: number;
  created_at: string;
  submitted_at: string | null;
};

export type Quotation = {
  id: number;
  supplier: Ref;
  total_amount: number;
  currency: string;
  delivery_days: number | null;
  valid_until: string | null;
  is_selected: boolean;
  selection_reason: string | null;
  received_at: string;
};

export type PurchaseRequestDetail = PurchaseRequestSummary & {
  justification: string | null;
  budget_line: string | null;
  cancel_reason: string | null;
  approved_at: string | null;
  current_step: { id: number; order: number; count: number; role: { code: string; name: string } } | null;
  requires_competition: boolean;
  min_quotations: number;
  items: { id: number; product: Ref & { unit_code: string }; quantity: number; estimated_unit_price: number | null; origin_request_id: number | null }[];
  quotations: Quotation[];
  purchase_orders: { id: number; number: string; status: PurchaseOrderStatus; total_amount: number; currency: string; supplier_name: string }[];
  decisions: {
    decision: "APPROUVE" | "REJETE" | "RENVOYE";
    comment: string | null;
    at: string;
    by: { id: number; full_name: string };
    step: { order: number; role: { code: string; name: string } };
  }[];
  can: { edit: boolean; submit: boolean; decide: boolean; quote: boolean; order: boolean; cancel: boolean };
};

export type PurchaseOptions = {
  organizations: Ref[];
  departments: (Ref & { organization_id: number })[];
  warehouses: (Ref & { organization_id: number })[];
  suppliers: Ref[];
  currencies: string[];
  quotation_threshold: number;
  min_quotations: number;
};

export type PurchaseRequestInput = {
  organization_id?: number;
  department_id?: number | null;
  justification?: string;
  budget_line?: string;
  currency?: string;
  items: { product_id: number; quantity: number; estimated_unit_price?: number | null }[];
  submit?: boolean;
};

export type PurchaseOrderSummary = {
  id: number;
  number: string;
  status: PurchaseOrderStatus;
  total_amount: number;
  currency: string;
  organization: { id: number; code: string };
  supplier: Ref;
  delivery_warehouse: Ref;
  purchase_request: { id: number; number: string } | null;
  created_by: { id: number; full_name: string };
  items_count: number;
  expected_date: string | null;
  created_at: string;
};

export type PurchaseOrderItem = {
  id: number;
  product: Ref & { unit_code: string; is_lot_tracked: boolean; is_perishable: boolean; requires_qc: boolean };
  qty_ordered: number;
  qty_received: number;
  qty_remaining: number;
  unit_price: number;
};

export type PurchaseOrderDetail = PurchaseOrderSummary & {
  status_reason: string | null;
  validated_by: { id: number; full_name: string } | null;
  validated_at: string | null;
  sent_at: string | null;
  closed_at: string | null;
  items: PurchaseOrderItem[];
  deliveries: {
    id: number; number: string; status: string; supplier_delivery_note: string | null; received_at: string; received_by_name: string;
    lines: {
      purchase_order_item_id: number | null; product_code: string; lot_number: string; expiry_date: string | null; lot_status: string;
      quantity: number; qty_rejected: number; rejection_reason: string | null;
    }[];
  }[];
  can: { validate: boolean; send: boolean; cancel: boolean; close: boolean; receive: boolean };
};

export type DeliveryLine = {
  purchase_order_item_id: number;
  quantity: number;
  qty_rejected?: number;
  rejection_reason?: string;
  lot_number?: string;
  expiry_date?: string;
};

type Ctx = { token: string; locale: string };

async function get<T>(ctx: Ctx, path: string): Promise<T> {
  const res = await fetch(`${API_URL}/api/v1${path}`, { headers: headers(ctx.locale, ctx.token), cache: "no-store" });
  if (!res.ok) throw await toApiError(res);
  return (await res.json()) as T;
}

async function send<T>(ctx: Ctx, method: "POST" | "PATCH" | "DELETE", path: string, body: unknown, idempotent = false): Promise<T> {
  const h = headers(ctx.locale, ctx.token);
  if (idempotent) h["Idempotency-Key"] = newKey();
  const res = await fetch(`${API_URL}/api/v1${path}`, { method, headers: h, body: method === "DELETE" ? undefined : JSON.stringify(body) });
  if (!res.ok) throw await toApiError(res);
  return ((await res.json()) as { data: T }).data;
}

const pr = (id: number) => `/purchase-requests/${id}`;
const po = (id: number) => `/purchase-orders/${id}`;

export const procurementApi = {
  suppliers: (ctx: Ctx, params: { q?: string; active?: boolean } = {}) =>
    get<{ data: Supplier[]; can: { manage: boolean } }>(ctx, `/suppliers${query(params)}`),
  createSupplier: (ctx: Ctx, body: SupplierInput) => send<Supplier>(ctx, "POST", "/suppliers", body),
  updateSupplier: (ctx: Ctx, id: number, body: SupplierInput) => send<Supplier>(ctx, "PATCH", `/suppliers/${id}`, body),

  requests: (ctx: Ctx, params: { view?: PurchaseRequestView; status?: string; q?: string; cursor?: string | null }) =>
    get<{ data: PurchaseRequestSummary[]; next_cursor: string | null }>(ctx, `/purchase-requests${query(params)}`),
  options: (ctx: Ctx) => get<{ data: PurchaseOptions }>(ctx, "/purchase-requests/options").then((r) => r.data),
  request: (ctx: Ctx, id: number) => get<{ data: PurchaseRequestDetail }>(ctx, pr(id)).then((r) => r.data),
  createRequest: (ctx: Ctx, body: PurchaseRequestInput) => send<PurchaseRequestDetail>(ctx, "POST", "/purchase-requests", body, true),
  updateRequest: (ctx: Ctx, id: number, body: Partial<PurchaseRequestInput>) => send<PurchaseRequestDetail>(ctx, "PATCH", pr(id), body),
  submit: (ctx: Ctx, id: number) => send<PurchaseRequestDetail>(ctx, "POST", `${pr(id)}/submit`, {}),
  decide: (ctx: Ctx, id: number, decision: "APPROUVE" | "REJETE" | "RENVOYE", comment?: string) =>
    send<PurchaseRequestDetail>(ctx, "POST", `${pr(id)}/decisions`, { decision, comment }, true),
  cancelRequest: (ctx: Ctx, id: number, reason: string) => send<PurchaseRequestDetail>(ctx, "POST", `${pr(id)}/cancel`, { reason }),
  addQuotation: (ctx: Ctx, id: number, body: { supplier_id: number; total_amount: number; currency?: string; delivery_days?: number; valid_until?: string }) =>
    send<PurchaseRequestDetail>(ctx, "POST", `${pr(id)}/quotations`, body, true),
  deleteQuotation: (ctx: Ctx, id: number, quotationId: number) => send<PurchaseRequestDetail>(ctx, "DELETE", `${pr(id)}/quotations/${quotationId}`, null),
  selectQuotation: (ctx: Ctx, id: number, quotationId: number, reason: string) =>
    send<PurchaseRequestDetail>(ctx, "POST", `${pr(id)}/quotations/${quotationId}/select`, { reason }),

  orders: (ctx: Ctx, params: { view?: PurchaseOrderView; status?: string; q?: string; cursor?: string | null }) =>
    get<{ data: PurchaseOrderSummary[]; next_cursor: string | null }>(ctx, `/purchase-orders${query(params)}`),
  order: (ctx: Ctx, id: number) => get<{ data: PurchaseOrderDetail }>(ctx, po(id)).then((r) => r.data),
  createOrder: (
    ctx: Ctx,
    body: {
      purchase_request_id: number; supplier_id?: number; delivery_warehouse_id: number; expected_date?: string;
      lines?: { purchase_request_item_id: number; unit_price?: number; quantity?: number }[];
    },
  ) => send<PurchaseOrderDetail>(ctx, "POST", "/purchase-orders", body, true),
  approveOrder: (ctx: Ctx, id: number, decision: "APPROUVE" | "REJETE", comment?: string) =>
    send<PurchaseOrderDetail>(ctx, "POST", `${po(id)}/approve`, { decision, comment }),
  sendOrder: (ctx: Ctx, id: number) => send<PurchaseOrderDetail>(ctx, "POST", `${po(id)}/send`, {}),
  cancelOrder: (ctx: Ctx, id: number, reason: string) => send<PurchaseOrderDetail>(ctx, "POST", `${po(id)}/cancel`, { reason }),
  closeOrder: (ctx: Ctx, id: number, reason: string) => send<PurchaseOrderDetail>(ctx, "POST", `${po(id)}/close`, { reason }),
  receive: (ctx: Ctx, body: { purchase_order_id: number; supplier_delivery_note?: string; comment?: string; lines: DeliveryLine[] }) =>
    send<PurchaseOrderDetail>(ctx, "POST", "/deliveries", body, true),
};

/** Nombre saisi en français ou en anglais (virgule ou point, espaces). */
export const parseNumber = (v: string) => Number(v.replace(",", ".").replace(/\s/g, ""));
