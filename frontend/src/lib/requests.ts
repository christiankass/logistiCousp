// Appels de l'API du module Demandes logistiques (/api/v1/requests).
// Les actions de workflow envoient If-Match (version vue à l'écran) : si la
// demande a changé entre-temps, l'API répond 409 VERSION au lieu d'écraser.

import { API_URL } from "./api";
import { headers, toApiError } from "./auth";
import { newKey, query, type Ref } from "./stock";

export const REQUEST_STATUSES = [
  "BROUILLON", "SOUMISE", "EN_VALIDATION", "APPROUVEE", "EN_PREPARATION", "EXPEDIEE",
  "LIVREE", "PARTIELLEMENT_SERVIE", "CLOTUREE", "REJETEE", "ANNULEE",
] as const;
export type RequestStatus = (typeof REQUEST_STATUSES)[number];
export const PRIORITIES = ["NORMALE", "HAUTE", "URGENTE"] as const;
export type Priority = (typeof PRIORITIES)[number];
export type RequestView = "all" | "mine" | "to_approve" | "to_execute";

export type RequestSummary = {
  id: number;
  number: string;
  status: RequestStatus;
  priority: Priority;
  needed_by: string | null;
  estimated_amount: number;
  version: number;
  organization: { id: number; code: string };
  requester: { id: number; full_name: string };
  department: Ref;
  destination_site: Ref;
  items_count: number;
  created_at: string;
  submitted_at: string | null;
};

export type Reservation = { lot_number: string; expiry_date: string | null; quantity: number; status: string; expires_at: string | null };

export type RequestItem = {
  id: number;
  product: Ref & { unit_code: string };
  qty_requested: number;
  qty_approved: number | null;
  qty_reserved: number;
  qty_shipped: number;
  qty_received: number;
  source_warehouse: Ref | null;
  comment: string | null;
  reservations: Reservation[];
};

export type RequestDetail = RequestSummary & {
  justification: string | null;
  allow_partial: boolean;
  preferred_warehouse: Ref | null;
  current_step: { id: number; order: number; count: number; is_last: boolean; role: { code: string; name: string } } | null;
  approved_at: string | null;
  closed_at: string | null;
  updated_at: string;
  items: RequestItem[];
  shipments: {
    id: number; number: string; status: string; carrier: string | null; waybill_number: string | null;
    dispatched_at: string | null; delivered_at: string | null; received_by_name: string | null;
  }[];
  can: { edit: boolean; submit: boolean; decide: boolean; prepare: boolean; ship: boolean; receive: boolean; cancel: boolean; close: boolean };
};

export type HistoryEvent = {
  kind: "STATUT" | "DECISION";
  at: string;
  by: { id: number; full_name: string };
  comment: string | null;
  from_status?: RequestStatus | null;
  to_status?: RequestStatus;
  decision?: "APPROUVE" | "REJETE" | "RENVOYE";
  step?: { order: number; role: { code: string; name: string } };
};

export type Availability = {
  item_id: number;
  product: Ref & { unit_code: string };
  qty_requested: number;
  proposal: { warehouse_id: number; quantity: number } | null;
  warehouses: (Ref & { is_frozen: boolean; qty_available: number })[];
};

export type RequestOptions = {
  departments: (Ref & { organization: { id: number; code: string }; site_id: number | null })[];
  sites: (Ref & { organization_id: number })[];
  warehouses: (Ref & { organization_id: number })[];
  priorities: Priority[];
};

export type DraftInput = {
  department_id: number;
  destination_site_id?: number;
  preferred_warehouse_id?: number | null;
  priority: Priority;
  needed_by?: string | null;
  justification?: string;
  allow_partial: boolean;
  items: { product_id: number; qty_requested: number; comment?: string }[];
  submit?: boolean;
};

export type Decision = {
  decision: "APPROUVE" | "REJETE" | "RENVOYE";
  comment?: string;
  allow_partial?: boolean;
  allocation?: { item_id: number; warehouse_id: number; quantity: number }[];
};

type Ctx = { token: string; locale: string };

async function get<T>(ctx: Ctx, path: string): Promise<T> {
  const res = await fetch(`${API_URL}/api/v1${path}`, { headers: headers(ctx.locale, ctx.token), cache: "no-store" });
  if (!res.ok) throw await toApiError(res);
  return (await res.json()) as T;
}

async function send(
  ctx: Ctx, method: "POST" | "PATCH", path: string, body: unknown,
  opts: { idempotent?: boolean; version?: number } = {},
): Promise<RequestDetail> {
  const h = headers(ctx.locale, ctx.token);
  if (opts.idempotent) h["Idempotency-Key"] = newKey();
  if (opts.version !== undefined) h["If-Match"] = `"${opts.version}"`;
  const res = await fetch(`${API_URL}/api/v1${path}`, { method, headers: h, body: JSON.stringify(body) });
  if (!res.ok) throw await toApiError(res);
  return ((await res.json()) as { data: RequestDetail }).data;
}

export const requestsApi = {
  list: (ctx: Ctx, params: { view?: RequestView; status?: string; q?: string; cursor?: string | null }) =>
    get<{ data: RequestSummary[]; next_cursor: string | null }>(ctx, `/requests${query(params)}`),
  show: (ctx: Ctx, id: number) => get<{ data: RequestDetail }>(ctx, `/requests/${id}`).then((r) => r.data),
  options: (ctx: Ctx) => get<{ data: RequestOptions }>(ctx, "/requests/options").then((r) => r.data),
  history: (ctx: Ctx, id: number) => get<{ data: HistoryEvent[] }>(ctx, `/requests/${id}/history`).then((r) => r.data),
  availability: (ctx: Ctx, id: number) => get<{ data: Availability[] }>(ctx, `/requests/${id}/availability`).then((r) => r.data),
  create: (ctx: Ctx, body: DraftInput) => send(ctx, "POST", "/requests", body, { idempotent: true }),
  update: (ctx: Ctx, id: number, version: number, body: Partial<DraftInput>) => send(ctx, "PATCH", `/requests/${id}`, body, { version }),
  submit: (ctx: Ctx, id: number, version: number) => send(ctx, "POST", `/requests/${id}/submit`, {}, { version }),
  decide: (ctx: Ctx, id: number, version: number, body: Decision) =>
    send(ctx, "POST", `/requests/${id}/decisions`, body, { idempotent: true, version }),
  prepare: (ctx: Ctx, id: number, version: number) => send(ctx, "POST", `/requests/${id}/prepare`, {}, { version }),
  ship: (ctx: Ctx, id: number, version: number, body: { carrier?: string; waybill_number?: string; comment?: string }) =>
    send(ctx, "POST", `/requests/${id}/ship`, body, { idempotent: true, version }),
  receipt: (ctx: Ctx, id: number, version: number, body: { lines: { item_id: number; qty_received: number; reason?: string }[]; comment?: string }) =>
    send(ctx, "POST", `/requests/${id}/receipt`, body, { idempotent: true, version }),
  cancel: (ctx: Ctx, id: number, version: number, reason: string) => send(ctx, "POST", `/requests/${id}/cancel`, { reason }, { version }),
  close: (ctx: Ctx, id: number, version: number, reason?: string) => send(ctx, "POST", `/requests/${id}/close`, { reason }, { version }),
};
