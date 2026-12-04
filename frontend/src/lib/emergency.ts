// Appels de l'API du module Urgences : opérations (/emergencies) et
// expéditions (/shipments).

import { apiGet, apiSend, type Ctx } from "./client";
import { query, type Ref } from "./stock";

export const OPERATION_STATUSES = ["PREPARATION", "ACTIVE", "DESESCALADE", "CLOTUREE"] as const;
export type OperationStatus = (typeof OPERATION_STATUSES)[number];
export type Hazard = "CHOLERA" | "EBOLA" | "MPOX" | "ROUGEOLE" | "COVID19" | "PALUDISME" | "INONDATION" | "DEPLACEMENT" | "AUTRE";
export type TeamRole = "COORDINATION" | "LOGISTIQUE" | "EPIDEMIOLOGIE" | "PRISE_EN_CHARGE" | "LABORATOIRE" | "WASH" | "COMMUNICATION";
export const SHIPMENT_STATUSES = ["PREPAREE", "EN_TRANSIT", "LIVREE", "LIVREE_AVEC_ECART", "PERDUE"] as const;
export type ShipmentStatus = (typeof SHIPMENT_STATUSES)[number];

type Person = { id: number; full_name: string };
export type RequestStatus = "BROUILLON" | "SOUMISE" | "EN_VALIDATION" | "APPROUVEE" | "EN_PREPARATION" | "EXPEDIEE" | "LIVREE" | "PARTIELLEMENT_SERVIE" | "CLOTUREE" | "REJETEE" | "ANNULEE";

export type OperationSummary = {
  id: number; code: string; name: string; hazard: Hazard; status: OperationStatus; organization: { id: number; code: string };
  province: Ref; zone_description: string | null; coordinator: Person; started_at: string; ended_at: string | null;
  requests_count: number; deployed_count: number;
};

export type Need = {
  id: number; product: Ref & { unit_code: string }; qty_needed: number; qty_requested: number; qty_approved: number;
  qty_shipped: number; qty_held: number; coverage: number | null;
  stock: { warehouse_id: number; warehouse_code: string; available: number; preemptable: number }[];
};

export type OperationDetail = OperationSummary & {
  closing_notes: string | null;
  needs: Need[];
  requests: { id: number; number: string; status: RequestStatus; requester: string; destination: string; submitted_at: string | null }[];
  missions: { id: number; number: string; status: string; destination: string; plate_number: string | null; distance_km: number | null }[];
  shipments: { id: number; number: string; status: ShipmentStatus; carrier: string | null; request_number: string }[];
  team: { user_id: number; full_name: string; team_role: TeamRole; deployed_from: string; deployed_to: string | null; active: boolean }[];
  holds: { warehouse_code: string; product_code: string; product_name: string; unit_code: string; quantity: number; expires_at: string }[];
  next_statuses: OperationStatus[];
  can: { manage: boolean; contribute: boolean; mobilize: boolean; preempt: boolean; ship: boolean };
};

export type EmergencyOptions = {
  organizations: Ref[]; provinces: Ref[]; hazards: Hazard[]; team_roles: TeamRole[];
  users: (Person & { organization_id: number })[];
  products: (Ref & { unit_code: string })[];
  warehouses: (Ref & { organization_id: number; site_id: number })[];
  departments: (Ref & { organization_id: number; site_id: number | null })[];
  sites: (Ref & { organization_id: number })[];
};

export type Report = {
  operation: OperationSummary & { closing_notes: string | null };
  generated_at: string;
  needs: Omit<Need, "stock">[];
  requests: { count: number; by_status: Record<string, number> };
  stock_value_shipped: number;
  missions: { count: number; distance_km: number; fuel: { currency: string; liters: number; cost: number }[] };
  team: { people: number; person_days: number };
  shipments: Record<string, number>;
};

export type ShipmentSummary = {
  id: number; number: string; status: ShipmentStatus; request: { id: number; number: string }; destination: { code: string; name: string };
  operation: { id: number; code: string } | null; mission: { id: number; number: string; plate_number: string | null } | null;
  carrier: string | null; waybill_number: string | null; last_location: string | null; dispatched_at: string | null;
  delivered_at: string | null; received_by_name: string | null; created_at: string;
};

export type ShipmentDetail = ShipmentSummary & {
  events: { id: number; status: ShipmentStatus; location: string | null; latitude: number | null; longitude: number | null; note: string | null; recorded_by: string; occurred_at: string }[];
  items: { code: string; name: string; unit_code: string; qty_approved: number | null; qty_shipped: number }[];
  can: { track: boolean };
};

export type ShipmentEvent = {
  status: ShipmentStatus; location?: string; latitude?: number; longitude?: number; note?: string; received_by_name?: string;
};

const e = (id: number) => `/emergencies/${id}`;

export const emergencyApi = {
  list: (ctx: Ctx, params: { status?: string; q?: string } = {}) =>
    apiGet<{ data: OperationSummary[]; can: { open: boolean } }>(ctx, `/emergencies${query(params)}`),
  options: (ctx: Ctx) => apiGet<{ data: EmergencyOptions }>(ctx, "/emergencies/options").then((r) => r.data),
  get: (ctx: Ctx, id: number) => apiGet<{ data: OperationDetail }>(ctx, e(id)).then((r) => r.data),
  open: (ctx: Ctx, body: { organization_id?: number; name: string; hazard: Hazard; province_id: number; zone_description?: string; status?: OperationStatus }) =>
    apiSend<OperationDetail>(ctx, "POST", "/emergencies", body, true),
  transition: (ctx: Ctx, id: number, status: OperationStatus, closing_notes?: string) =>
    apiSend<OperationDetail>(ctx, "POST", `${e(id)}/status`, { status, closing_notes }),
  saveNeed: (ctx: Ctx, id: number, product_id: number, qty_needed: number) => apiSend<OperationDetail>(ctx, "POST", `${e(id)}/needs`, { product_id, qty_needed }),
  deleteNeed: (ctx: Ctx, id: number, need: number) => apiSend<OperationDetail>(ctx, "DELETE", `${e(id)}/needs/${need}`, null),
  deploy: (ctx: Ctx, id: number, body: { user_id: number; team_role: TeamRole; deployed_from: string; deployed_to?: string | null }) =>
    apiSend<OperationDetail>(ctx, "POST", `${e(id)}/teams`, body),
  release: (ctx: Ctx, id: number, body: { user_id: number; deployed_from: string; deployed_to: string }) =>
    apiSend<OperationDetail>(ctx, "POST", `${e(id)}/teams/release`, body),
  mobilize: (ctx: Ctx, id: number, body: { department_id: number; preferred_warehouse_id?: number; destination_site_id?: number; justification?: string; allow_partial?: boolean; items: { product_id: number; qty_requested: number }[] }) =>
    apiSend<{ request_id: number; number: string }>(ctx, "POST", `${e(id)}/mobilize`, body, true),
  preempt: (ctx: Ctx, id: number, body: { warehouse_id: number; product_id: number; quantity: number }) =>
    apiSend<{ held: string; wanted: string; released_requests: string[] }>(ctx, "POST", `${e(id)}/preempt`, body, true),
  report: (ctx: Ctx, id: number) => apiGet<{ data: Report }>(ctx, `${e(id)}/report`).then((r) => r.data),

  shipments: (ctx: Ctx, params: { status?: string; emergency_operation_id?: number; q?: string } = {}) =>
    apiGet<{ data: ShipmentSummary[]; can: { create: boolean } }>(ctx, `/shipments${query(params)}`),
  candidates: (ctx: Ctx) =>
    apiGet<{ data: { requests: { id: number; number: string; status: string; operation_code: string | null; destination: string }[]; missions: { id: number; number: string; destination: string; plate_number: string | null }[] } }>(ctx, "/shipments/candidates").then((r) => r.data),
  shipment: (ctx: Ctx, id: number) => apiGet<{ data: ShipmentDetail }>(ctx, `/shipments/${id}`).then((r) => r.data),
  createShipment: (ctx: Ctx, body: { request_id: number; mission_id?: number | null; carrier?: string; waybill_number?: string }) =>
    apiSend<ShipmentDetail>(ctx, "POST", "/shipments", body, true),
  addEvent: (ctx: Ctx, id: number, body: ShipmentEvent) => apiSend<ShipmentDetail>(ctx, "POST", `/shipments/${id}/events`, body, true),
};
