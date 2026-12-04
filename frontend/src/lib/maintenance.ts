// Appels de l'API du module Maintenance : tickets (/maintenance/tickets)
// et plans préventifs (/maintenance/plans).

import { apiGet, apiSend, type Ctx } from "./client";
import { query, type Ref } from "./stock";

export const TICKET_STATUSES = ["OUVERT", "AFFECTE", "EN_COURS", "EN_ATTENTE_PIECES", "RESOLU", "VALIDE", "ANNULE"] as const;
export type TicketStatus = (typeof TICKET_STATUSES)[number];
export const PRIORITIES = ["BASSE", "NORMALE", "HAUTE", "CRITIQUE"] as const;
export type Priority = (typeof PRIORITIES)[number];
export type TicketType = "CORRECTIVE" | "PREVENTIVE";
export type TicketView = "all" | "open" | "mine" | "assigned" | "to_validate";
export type TargetKind = "ASSET" | "VEHICLE";

export type TargetStatus = "DISPONIBLE" | "AFFECTE" | "EN_PANNE" | "EN_REPARATION" | "REFORME" | "EN_MISSION" | "EN_MAINTENANCE" | "IMMOBILISE";
export type Target = { kind: TargetKind; id: number; code: string; label: string; status?: TargetStatus };
type Person = { id: number; full_name: string };

export type TicketSummary = {
  id: number; number: string; status: TicketStatus; ticket_type: TicketType; priority: Priority; description: string;
  organization_id: number; target: Target; site: Ref; reported_by: Person; technician: Person | null;
  external_provider: string | null; created_at: string;
};

export type Part = {
  id: number; description: string; quantity: number; unit_cost: number | null; total: number | null;
  source: "STOCK" | "EXTERNE"; warehouse_code: string | null; lot_number: string | null;
};

export type TicketDetail = TicketSummary & {
  previous_status: TargetStatus | null; status_reason: string | null; plan: { id: number; name: string } | null;
  scheduled_for: string | null; resolved_at: string | null; resolved_by: Person | null; validated_by: Person | null;
  resolution_notes: string | null; labor_cost: number; currency: string;
  parts: Part[]; parts_cost: number; total_cost: number;
  technicians: (Person & { open_tickets: number })[] | null;
  warehouses: { id: number; code: string; name: string }[] | null;
  can: { assign: boolean; cancel: boolean; start: boolean; hold: boolean; resume: boolean; add_part: boolean; resolve: boolean; validate: boolean };
  validation_blocked: boolean;
};

export type Plan = {
  id: number; name: string; is_active: boolean; target: Target; interval_days: number | null; interval_km: number | null;
  last_done_at: string | null; last_done_km: number | null; next_due_at: string | null; next_due_km: number | null;
  current_km: number | null; due: "OVERDUE" | "SOON" | "OK" | null; open_ticket_id: number | null; can_manage: boolean;
};

export type TicketInput = { asset_id?: number; vehicle_id?: number; ticket_type?: TicketType; priority?: Priority; description: string };
export type PartInput = { warehouse_id?: number; product_id?: number; description?: string; quantity: number; unit_cost?: number | null };
export type PlanInput = {
  asset_id?: number; vehicle_id?: number; name: string; interval_days?: number | null; interval_km?: number | null;
  last_done_at?: string | null; last_done_km?: number | null;
};

const tk = (id: number) => `/maintenance/tickets/${id}`;

export const maintenanceApi = {
  tickets: (ctx: Ctx, params: { view?: TicketView; status?: string; q?: string; asset_id?: number; vehicle_id?: number; cursor?: string | null }) =>
    apiGet<{ data: TicketSummary[]; next_cursor: string | null; can: { report: boolean; manage: boolean } }>(ctx, `/maintenance/tickets${query(params)}`),
  ticket: (ctx: Ctx, id: number) => apiGet<{ data: TicketDetail }>(ctx, tk(id)).then((r) => r.data),
  report: (ctx: Ctx, body: TicketInput) => apiSend<TicketDetail>(ctx, "POST", "/maintenance/tickets", body, true),
  assign: (ctx: Ctx, id: number, body: { technician_id?: number | null; external_provider?: string | null; scheduled_for?: string | null }) =>
    apiSend<TicketDetail>(ctx, "POST", `${tk(id)}/assign`, body),
  step: (ctx: Ctx, id: number, action: "start" | "hold" | "resume") => apiSend<TicketDetail>(ctx, "POST", `${tk(id)}/${action}`, {}),
  addPart: (ctx: Ctx, id: number, body: PartInput) => apiSend<TicketDetail>(ctx, "POST", `${tk(id)}/parts`, body, true),
  resolve: (ctx: Ctx, id: number, body: { resolution_notes: string; labor_cost?: number | null; currency?: string }) =>
    apiSend<TicketDetail>(ctx, "POST", `${tk(id)}/resolve`, body),
  validate: (ctx: Ctx, id: number, decision: "APPROUVE" | "REJETE", comment?: string) =>
    apiSend<TicketDetail>(ctx, "POST", `${tk(id)}/validate`, { decision, comment }),
  cancel: (ctx: Ctx, id: number, reason: string) => apiSend<TicketDetail>(ctx, "POST", `${tk(id)}/cancel`, { reason }),
  plans: (ctx: Ctx) => apiGet<{ data: Plan[]; can: { manage: boolean } }>(ctx, "/maintenance/plans"),
  createPlan: (ctx: Ctx, body: PlanInput) => apiSend<{ id: number }>(ctx, "POST", "/maintenance/plans", body),
  updatePlan: (ctx: Ctx, id: number, body: Partial<PlanInput> & { is_active?: boolean }) =>
    apiSend<{ id: number }>(ctx, "PATCH", `/maintenance/plans/${id}`, body),
  runPlans: (ctx: Ctx) => apiSend<{ created: number; ids: number[] }>(ctx, "POST", "/maintenance/plans/run", {}),
};
