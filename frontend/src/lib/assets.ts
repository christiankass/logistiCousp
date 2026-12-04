// Appels de l'API du module Patrimoine (/api/v1/assets) : registre des
// équipements, fiche, affectation, retour, transfert, réforme et
// recherche par QR code.

import { apiGet, apiSend, type Ctx } from "./client";
import { query, type Ref } from "./stock";

export const ASSET_STATUSES = ["DISPONIBLE", "AFFECTE", "EN_PANNE", "EN_REPARATION", "REFORME"] as const;
export type AssetStatus = (typeof ASSET_STATUSES)[number];
export const ASSET_CONDITIONS = ["NEUF", "BON", "MOYEN", "MAUVAIS", "HORS_USAGE"] as const;
export type AssetCondition = (typeof ASSET_CONDITIONS)[number];
export const DISPOSAL_MODES = ["DESTRUCTION", "VENTE", "DON", "RECYCLAGE"] as const;
export type DisposalMode = (typeof DISPOSAL_MODES)[number];
export type AssetView = "all" | "assigned" | "down" | "disposals";

export type AssetSummary = {
  id: number;
  inventory_number: string;
  qr_payload: string;
  designation: string;
  brand: string | null;
  model: string | null;
  serial_number: string | null;
  status: AssetStatus;
  condition: AssetCondition;
  organization: { id: number; code: string };
  category: Ref;
  site: Ref;
  department: Ref | null;
  location_detail: string | null;
  assigned_to: string | null;
};

export type AssetAssignment = {
  id: number;
  document_number: string;
  assignee: { id: number; full_name: string } | null;
  department: { id: number; name: string } | null;
  assigned_at: string;
  returned_at: string | null;
  return_condition: AssetCondition | null;
  assigned_by: string;
};

export type AssetEvent = {
  type: "CREATION" | "AFFECTATION" | "RETOUR" | "TRANSFERT" | "PANNE" | "REPARATION" | "INVENTAIRE" | "REFORME";
  from_status: AssetStatus | null;
  to_status: AssetStatus | null;
  details: Record<string, unknown>;
  by: string;
  at: string;
};

export type AssetDetail = AssetSummary & {
  product_id: number | null;
  acquisition_date: string | null;
  acquisition_value: number | null;
  currency: string;
  funding_source: string | null;
  commissioning_date: string | null;
  warranty_end: string | null;
  useful_life_months: number | null;
  created_at: string;
  current_assignment: AssetAssignment | null;
  assignments: AssetAssignment[];
  events: AssetEvent[];
  disposal: {
    pv_number: string; reason: string; disposal_mode: DisposalMode; residual_value: number | null;
    proposed_by: string; approved_by: string | null; approved_at: string | null;
  } | null;
  can: { edit: boolean; assign: boolean; return: boolean; transfer: boolean; dispose: boolean; decide_disposal: boolean };
};

export type AssetOptions = {
  sites: (Ref & { organization_id: number; manage: boolean })[];
  departments: (Ref & { organization_id: number })[];
  categories: (Ref & { kind: string })[];
  users: { id: number; full_name: string; organization_id: number }[];
  conditions: AssetCondition[];
  disposal_modes: DisposalMode[];
  currencies: string[];
};

export type AssetInput = {
  site_id?: number;
  category_id?: number;
  designation?: string;
  brand?: string | null;
  model?: string | null;
  serial_number?: string | null;
  acquisition_date?: string | null;
  commissioning_date?: string | null;
  warranty_end?: string | null;
  acquisition_value?: number | null;
  currency?: string;
  funding_source?: string | null;
  condition?: AssetCondition;
  department_id?: number | null;
  location_detail?: string | null;
  useful_life_months?: number | null;
};

const a = (id: number) => `/assets/${id}`;

export const assetsApi = {
  list: (ctx: Ctx, params: { view?: AssetView; status?: string; site_id?: number | ""; q?: string; cursor?: string | null }) =>
    apiGet<{ data: AssetSummary[]; next_cursor: string | null; can: { create: boolean } }>(ctx, `/assets${query(params)}`),
  options: (ctx: Ctx) => apiGet<{ data: AssetOptions }>(ctx, "/assets/options").then((r) => r.data),
  get: (ctx: Ctx, id: number) => apiGet<{ data: AssetDetail }>(ctx, a(id)).then((r) => r.data),
  lookup: (ctx: Ctx, code: string) => apiGet<{ data: AssetDetail }>(ctx, `/assets/lookup${query({ code })}`).then((r) => r.data),
  create: (ctx: Ctx, body: AssetInput) => apiSend<AssetDetail>(ctx, "POST", "/assets", body, true),
  update: (ctx: Ctx, id: number, body: AssetInput) => apiSend<AssetDetail>(ctx, "PATCH", a(id), body),
  assign: (ctx: Ctx, id: number, body: { assignee_user_id?: number | null; department_id?: number | null; note?: string }) =>
    apiSend<AssetDetail>(ctx, "POST", `${a(id)}/assign`, body, true),
  returnAsset: (ctx: Ctx, id: number, condition: AssetCondition, note?: string) =>
    apiSend<AssetDetail>(ctx, "POST", `${a(id)}/return`, { condition, note }),
  transfer: (ctx: Ctx, id: number, body: { site_id: number; department_id?: number | null; location_detail?: string }) =>
    apiSend<AssetDetail>(ctx, "POST", `${a(id)}/transfer`, body),
  proposeDisposal: (ctx: Ctx, id: number, body: { reason: string; disposal_mode: DisposalMode; residual_value?: number | null }) =>
    apiSend<AssetDetail>(ctx, "POST", `${a(id)}/disposal`, body, true),
  decideDisposal: (ctx: Ctx, id: number, decision: "APPROUVE" | "REJETE", comment?: string) =>
    apiSend<AssetDetail>(ctx, "POST", `${a(id)}/disposal/decision`, { decision, comment }),
};
