// Appels de l'API du module Parc automobile : véhicules et documents
// (/vehicles), chauffeurs (/drivers), missions (/missions) et relevés de
// carburant (/fuel-records).

import { apiGet, apiSend, type Ctx } from "./client";
import { query, type Ref } from "./stock";

export const VEHICLE_STATUSES = ["DISPONIBLE", "EN_MISSION", "EN_MAINTENANCE", "IMMOBILISE", "REFORME"] as const;
export type VehicleStatus = (typeof VEHICLE_STATUSES)[number];
export const MISSION_STATUSES = ["DEMANDEE", "PLANIFIEE", "EN_COURS", "TERMINEE", "CLOTUREE", "REJETEE", "ANNULEE"] as const;
export type MissionStatus = (typeof MISSION_STATUSES)[number];
export type MissionView = "all" | "to_plan" | "mine" | "driving" | "in_progress";
export type VehicleType = "BERLINE" | "4X4" | "PICKUP" | "MINIBUS" | "CAMION" | "MOTO" | "AMBULANCE" | "BATEAU";
export type FuelType = "ESSENCE" | "DIESEL" | "HYBRIDE" | "ELECTRIQUE";
export type DocumentType = "ASSURANCE" | "CONTROLE_TECHNIQUE" | "VIGNETTE" | "CARTE_ROSE" | "AUTORISATION";

export type Vehicle = {
  id: number; organization_id: number; plate_number: string; brand: string | null; model: string | null;
  vehicle_type: VehicleType; fuel_type: FuelType; status: VehicleStatus; current_odometer_km: number; tank_capacity_l: number | null;
  chassis_number: string | null; site: Ref; documents_valid_to: Partial<Record<DocumentType, string>>;
  missing_documents: DocumentType[]; available_for_missions: boolean;
};

export type FuelRecord = {
  id: number; record_type: string; liters: number; unit_price: number | null; currency: string; odometer_km: number;
  station: string | null; is_full_tank: boolean; occurred_at: string; recorded_by: string; l_per_100km: number | null; anomaly: boolean;
};

export type VehicleDetail = Vehicle & {
  documents: { id: number; doc_type: DocumentType; reference: string | null; valid_from: string; valid_to: string }[];
  missions: { id: number; number: string; status: MissionStatus; destination: string; distance_km: number | null; driver: string | null }[];
  fuel_records: FuelRecord[];
  average_l_per_100km: number | null;
  can: { edit: boolean; record_fuel: boolean };
};

export type Driver = {
  id: number; organization_id: number; full_name: string; license_number: string; license_categories: string;
  license_valid_to: string; license_expired: boolean; user_id: number | null; email: string | null; is_active: boolean;
};

export type FleetOptions = {
  sites: (Ref & { organization_id: number; manage: boolean; request: boolean })[];
  organizations: Ref[];
  users: { id: number; full_name: string; organization_id: number }[];
  vehicle_types: VehicleType[]; fuel_types: FuelType[]; document_types: DocumentType[]; required_documents: DocumentType[]; currencies: string[];
};

export type MissionSummary = {
  id: number; number: string; status: MissionStatus; purpose: string; destination: string; organization_id: number;
  origin_site: Ref; requested_by: { id: number; full_name: string };
  vehicle: { id: number; plate_number: string; label: string } | null; driver: { id: number; full_name: string } | null;
  planned_start: string; planned_end: string; emergency_operation_id: number | null;
};

export type MissionDetail = MissionSummary & {
  status_reason: string | null; odometer_start: number | null; odometer_end: number | null; odometer_note: string | null;
  distance_km: number | null; fuel_start_l: number | null; fuel_end_l: number | null; departed_at: string | null;
  returned_at: string | null; created_at: string; vehicle_odometer_km: number | null;
  fuel_records: { id: number; liters: number; odometer_km: number; station: string | null; occurred_at: string }[];
  candidates: {
    vehicles: { id: number; plate_number: string; label: string; vehicle_type: VehicleType; status: VehicleStatus; missing_documents: DocumentType[]; unavailable: "STATUS" | "BUSY" | "DOCUMENTS" | null }[];
    drivers: { id: number; full_name: string; license_valid_to: string; unavailable: "BUSY" | "LICENSE" | null }[];
  } | null;
  can: { plan: boolean; reject: boolean; cancel: boolean; start: boolean; finish: boolean; close: boolean; record_fuel: boolean };
};

export type FuelInput = {
  vehicle_id: number; mission_id?: number; liters: number; odometer_km: number; unit_price?: number | null;
  currency?: string; station?: string; is_full_tank?: boolean; record_type?: string;
};

const m = (id: number) => `/missions/${id}`;

export const fleetApi = {
  vehicles: (ctx: Ctx, params: { status?: string; q?: string } = {}) =>
    apiGet<{ data: Vehicle[]; can: { manage: boolean } }>(ctx, `/vehicles${query(params)}`),
  options: (ctx: Ctx) => apiGet<{ data: FleetOptions }>(ctx, "/vehicles/options").then((r) => r.data),
  vehicle: (ctx: Ctx, id: number) => apiGet<{ data: VehicleDetail }>(ctx, `/vehicles/${id}`).then((r) => r.data),
  createVehicle: (ctx: Ctx, body: Record<string, unknown>) => apiSend<VehicleDetail>(ctx, "POST", "/vehicles", body),
  updateVehicle: (ctx: Ctx, id: number, body: Record<string, unknown>) => apiSend<VehicleDetail>(ctx, "PATCH", `/vehicles/${id}`, body),
  addDocument: (ctx: Ctx, id: number, body: { doc_type: DocumentType; reference?: string; valid_from: string; valid_to: string }) =>
    apiSend<VehicleDetail>(ctx, "POST", `/vehicles/${id}/documents`, body),
  recordFuel: (ctx: Ctx, body: FuelInput) =>
    apiSend<{ id: number; anomaly: { consumption: number; average: number; deviation: number } | null }>(ctx, "POST", "/fuel-records", body, true),

  drivers: (ctx: Ctx) => apiGet<{ data: Driver[]; can: { manage: boolean } }>(ctx, "/drivers"),
  createDriver: (ctx: Ctx, body: Record<string, unknown>) => apiSend<{ id: number }>(ctx, "POST", "/drivers", body),
  updateDriver: (ctx: Ctx, id: number, body: Record<string, unknown>) => apiSend<{ id: number }>(ctx, "PATCH", `/drivers/${id}`, body),

  missions: (ctx: Ctx, params: { view?: MissionView; status?: string; q?: string; cursor?: string | null }) =>
    apiGet<{ data: MissionSummary[]; next_cursor: string | null; can: { request: boolean } }>(ctx, `/missions${query(params)}`),
  mission: (ctx: Ctx, id: number) => apiGet<{ data: MissionDetail }>(ctx, m(id)).then((r) => r.data),
  requestMission: (ctx: Ctx, body: { origin_site_id: number; purpose: string; destination: string; planned_start: string; planned_end: string }) =>
    apiSend<MissionDetail>(ctx, "POST", "/missions", body, true),
  plan: (ctx: Ctx, id: number, body: { vehicle_id: number; driver_id: number }) => apiSend<MissionDetail>(ctx, "POST", `${m(id)}/plan`, body),
  reject: (ctx: Ctx, id: number, reason: string) => apiSend<MissionDetail>(ctx, "POST", `${m(id)}/reject`, { reason }),
  cancel: (ctx: Ctx, id: number, reason: string) => apiSend<MissionDetail>(ctx, "POST", `${m(id)}/cancel`, { reason }),
  start: (ctx: Ctx, id: number, body: { odometer_start: number; fuel_start_l?: number; odometer_note?: string }) =>
    apiSend<MissionDetail>(ctx, "POST", `${m(id)}/start`, body),
  finish: (ctx: Ctx, id: number, body: { odometer_end: number; fuel_end_l?: number }) => apiSend<MissionDetail>(ctx, "POST", `${m(id)}/finish`, body),
  close: (ctx: Ctx, id: number) => apiSend<MissionDetail>(ctx, "POST", `${m(id)}/close`, {}),
};
