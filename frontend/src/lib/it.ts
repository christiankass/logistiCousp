// Appels de l'API du module Parc informatique (/api/v1/it) : vue
// d'ensemble, matériel (fiche technique, attribution aux agents), licences
// logicielles, contrats de garantie ou de support, et « Mon matériel ».
// Le numéro d'inventaire, le QR code et l'historique viennent du
// Patrimoine ; les pannes de la Maintenance ; l'achat de l'Approvisionnement.

import type { AssetCondition, AssetStatus } from "./assets";
import { apiGet, apiSend, type Ctx } from "./client";
import type { Priority, TicketStatus } from "./maintenance";
import { query, type Ref } from "./stock";

export const IT_TYPES = [
  "POSTE_FIXE", "PORTABLE", "SERVEUR", "STOCKAGE", "RESEAU", "SECURITE", "ONDULEUR", "IMPRIMANTE", "TELEPHONIE", "PERIPHERIQUE", "AUTRE",
] as const;
export type ItType = (typeof IT_TYPES)[number];
export const CRITICALITIES = ["BASSE", "NORMALE", "HAUTE", "CRITIQUE"] as const;
export type Criticality = (typeof CRITICALITIES)[number];
export const LICENSE_TYPES = ["PERPETUELLE", "ABONNEMENT", "VOLUME", "OEM", "LIBRE"] as const;
export type LicenseType = (typeof LICENSE_TYPES)[number];
export const CONTRACT_TYPES = ["GARANTIE", "SUPPORT", "MAINTENANCE", "HEBERGEMENT", "CONNECTIVITE", "AUTRE"] as const;
export type ContractType = (typeof CONTRACT_TYPES)[number];
/** Échéance : échue, à renouveler (dans le délai d'alerte) ou à jour. */
export type Expiry = "expired" | "soon" | "ok" | null;

export type EquipmentView = "all" | "workstations" | "infrastructure" | "assigned" | "down" | "warranty";
export type LicenseView = "all" | "expiring" | "expired";
export type ContractView = "all" | "expiring" | "expired";
export const EQUIPMENT_VIEWS: EquipmentView[] = ["all", "workstations", "infrastructure", "assigned", "down", "warranty"];
export const LICENSE_VIEWS: LicenseView[] = ["all", "expiring", "expired"];
export const CONTRACT_VIEWS: ContractView[] = ["all", "expiring", "expired"];

export type EquipmentSummary = {
  id: number;
  inventory_number: string;
  designation: string;
  brand: string | null;
  model: string | null;
  serial_number: string | null;
  status: AssetStatus;
  condition: AssetCondition;
  it_type: ItType;
  hostname: string | null;
  ip_address: string | null;
  operating_system: string | null;
  criticality: Criticality;
  warranty_end: string | null;
  organization: { id: number; code: string };
  site: Ref;
  location_detail: string | null;
  assigned_to: string | null;
};

export type ItAssignment = {
  id: number;
  document_number: string;
  assignee: { id: number; full_name: string } | null;
  department: { id: number; name: string } | null;
  assigned_at: string;
  returned_at: string | null;
  return_condition: AssetCondition | null;
  assigned_by: string;
};

export type PurchaseOrderRef = { id: number; number: string; status: string; supplier?: string };

export type EquipmentDetail = EquipmentSummary & {
  category: Ref;
  department: Ref | null;
  qr_payload: string;
  mac_address: string | null;
  processor: string | null;
  ram_gb: number | null;
  storage_gb: number | null;
  rack_location: string | null;
  notes: string | null;
  acquisition_date: string | null;
  acquisition_value: number | null;
  currency: string;
  funding_source: string | null;
  commissioning_date: string | null;
  useful_life_months: number | null;
  purchase_order: PurchaseOrderRef | null;
  current_assignment: ItAssignment | null;
  assignments: ItAssignment[];
  licenses: { id: number; number: string; name: string; version: string | null; valid_to: string | null; assigned_at: string }[];
  contracts: { id: number; number: string; title: string; contract_type: ContractType; end_date: string; service_level: string | null; supplier: string | null; is_active: boolean }[];
  tickets: { id: number; number: string; status: TicketStatus; priority: Priority; description: string; technician: string | null; created_at: string }[];
  can: { edit: boolean; assign: boolean; return: boolean; report: boolean; manage_licenses: boolean };
};

export type EquipmentInput = {
  site_id?: number;
  category_id?: number;
  it_type?: ItType;
  designation?: string;
  brand?: string | null;
  model?: string | null;
  serial_number?: string | null;
  acquisition_date?: string | null;
  warranty_end?: string | null;
  acquisition_value?: number | null;
  currency?: string;
  funding_source?: string | null;
  condition?: AssetCondition;
  department_id?: number | null;
  location_detail?: string | null;
  hostname?: string | null;
  ip_address?: string | null;
  mac_address?: string | null;
  operating_system?: string | null;
  processor?: string | null;
  ram_gb?: number | null;
  storage_gb?: number | null;
  rack_location?: string | null;
  criticality?: Criticality;
  purchase_order_id?: number | null;
  notes?: string | null;
};

export type LicenseSummary = {
  id: number;
  number: string;
  name: string;
  publisher: string | null;
  version: string | null;
  license_type: LicenseType;
  seats: number | null;
  seats_used: number;
  valid_from: string | null;
  valid_to: string | null;
  expiry: Expiry;
  is_active: boolean;
  organization: { id: number; code: string };
  supplier: { id: number; name: string } | null;
  cost: number | null;
  currency: string;
};

export type LicenseDetail = LicenseSummary & {
  license_key: string | null;
  has_key: boolean;
  notes: string | null;
  purchase_order: PurchaseOrderRef | null;
  created_at: string;
  assignments: {
    id: number;
    asset: { id: number; inventory_number: string; designation: string; hostname: string | null } | null;
    user: { id: number; full_name: string } | null;
    assigned_at: string;
    assigned_by: string;
    released_at: string | null;
  }[];
  can: { edit: boolean; assign: boolean; release: boolean };
};

export type LicenseInput = {
  organization_id?: number;
  name?: string;
  publisher?: string | null;
  version?: string | null;
  license_type?: LicenseType;
  license_key?: string | null;
  seats?: number | null;
  valid_from?: string | null;
  valid_to?: string | null;
  supplier_id?: number | null;
  purchase_order_id?: number | null;
  cost?: number | null;
  currency?: string;
  notes?: string | null;
  is_active?: boolean;
};

export type ContractSummary = {
  id: number;
  number: string;
  title: string;
  contract_type: ContractType;
  supplier: { id: number; name: string } | null;
  supplier_reference: string | null;
  start_date: string;
  end_date: string;
  expiry: Expiry;
  service_level: string | null;
  is_active: boolean;
  assets_count: number;
  organization: { id: number; code: string };
  cost: number | null;
  currency: string;
};

export type ContractDetail = ContractSummary & {
  support_contact: string | null;
  notes: string | null;
  purchase_order: PurchaseOrderRef | null;
  created_at: string;
  assets: { id: number; inventory_number: string; designation: string; status: AssetStatus; hostname: string | null; it_type: ItType }[];
  can: { edit: boolean };
};

export type ContractInput = {
  organization_id?: number;
  title?: string;
  contract_type?: ContractType;
  supplier_id?: number | null;
  supplier_reference?: string | null;
  start_date?: string;
  end_date?: string;
  service_level?: string | null;
  support_contact?: string | null;
  cost?: number | null;
  currency?: string;
  purchase_order_id?: number | null;
  notes?: string | null;
  is_active?: boolean;
  asset_ids?: number[];
};

export type ItOptions = {
  organizations: (Ref & { manage: boolean })[];
  sites: (Ref & { organization_id: number; manage: boolean })[];
  departments: (Ref & { organization_id: number })[];
  categories: Ref[];
  users: { id: number; full_name: string; organization_id: number }[];
  suppliers: Ref[];
  purchase_orders: { id: number; number: string; organization_id: number; status: string; supplier: string }[];
  equipment: { id: number; inventory_number: string; designation: string; hostname: string | null; it_type: ItType; organization_id: number }[];
  types: ItType[];
  criticalities: Criticality[];
  conditions: AssetCondition[];
  license_types: LicenseType[];
  contract_types: ContractType[];
  currencies: string[];
  expiry_alert_days: number;
};

export type Renewal = { kind: "license" | "contract" | "warranty"; id: number; number: string; label: string; date: string; expiry: Expiry };

export type ItOverview = {
  equipment: {
    total: number;
    by_type: { it_type: ItType; count: number }[];
    by_status: Partial<Record<AssetStatus, number>>;
    workstations: number;
    infrastructure: number;
  };
  open_tickets: number;
  tickets: { id: number; number: string; status: TicketStatus; priority: Priority; description: string; asset: { id: number; inventory_number: string; designation: string; hostname: string | null } }[];
  licenses: { active: number; seats: number; seats_used: number };
  contracts_active: number;
  renewals: Renewal[];
  alert_days: number;
  can: { manage: boolean };
};

export type MyEquipment = {
  equipment: EquipmentSummary[];
  licenses: { id: number; name: string; version: string | null; publisher: string | null; valid_to: string | null; expiry: Expiry; on_equipment: string | null }[];
  can: { report: boolean };
};

type Page<T> = { data: T[]; next_cursor: string | null; can: { create: boolean } };

const e = (id: number) => `/it/equipment/${id}`;
const l = (id: number) => `/it/licenses/${id}`;
const c = (id: number) => `/it/contracts/${id}`;

export const itApi = {
  overview: (ctx: Ctx) => apiGet<{ data: ItOverview }>(ctx, "/it/overview").then((r) => r.data),
  mine: (ctx: Ctx) => apiGet<{ data: MyEquipment }>(ctx, "/it/mine").then((r) => r.data),
  options: (ctx: Ctx) => apiGet<{ data: ItOptions }>(ctx, "/it/options").then((r) => r.data),

  equipment: (ctx: Ctx, params: { view?: EquipmentView; it_type?: string; status?: string; site_id?: number | ""; q?: string; cursor?: string | null }) =>
    apiGet<Page<EquipmentSummary>>(ctx, `/it/equipment${query(params)}`),
  getEquipment: (ctx: Ctx, id: number) => apiGet<{ data: EquipmentDetail }>(ctx, e(id)).then((r) => r.data),
  createEquipment: (ctx: Ctx, body: EquipmentInput) => apiSend<EquipmentDetail>(ctx, "POST", "/it/equipment", body, true),
  updateEquipment: (ctx: Ctx, id: number, body: EquipmentInput) => apiSend<EquipmentDetail>(ctx, "PATCH", e(id), body),
  assign: (ctx: Ctx, id: number, body: { assignee_user_id?: number | null; department_id?: number | null; note?: string }) =>
    apiSend<EquipmentDetail>(ctx, "POST", `${e(id)}/assign`, body, true),
  returnEquipment: (ctx: Ctx, id: number, condition: AssetCondition, note?: string) =>
    apiSend<EquipmentDetail>(ctx, "POST", `${e(id)}/return`, { condition, note }),

  licenses: (ctx: Ctx, params: { view?: LicenseView; q?: string; cursor?: string | null }) =>
    apiGet<Page<LicenseSummary>>(ctx, `/it/licenses${query(params)}`),
  getLicense: (ctx: Ctx, id: number) => apiGet<{ data: LicenseDetail }>(ctx, l(id)).then((r) => r.data),
  createLicense: (ctx: Ctx, body: LicenseInput) => apiSend<LicenseDetail>(ctx, "POST", "/it/licenses", body, true),
  updateLicense: (ctx: Ctx, id: number, body: LicenseInput) => apiSend<LicenseDetail>(ctx, "PATCH", l(id), body),
  assignLicense: (ctx: Ctx, id: number, body: { asset_id?: number; user_id?: number }) =>
    apiSend<LicenseDetail>(ctx, "POST", `${l(id)}/assignments`, body, true),
  releaseLicense: (ctx: Ctx, id: number, assignment: number) =>
    apiSend<LicenseDetail>(ctx, "POST", `${l(id)}/assignments/${assignment}/release`, {}),

  contracts: (ctx: Ctx, params: { view?: ContractView; contract_type?: string; q?: string; cursor?: string | null }) =>
    apiGet<Page<ContractSummary>>(ctx, `/it/contracts${query(params)}`),
  getContract: (ctx: Ctx, id: number) => apiGet<{ data: ContractDetail }>(ctx, c(id)).then((r) => r.data),
  createContract: (ctx: Ctx, body: ContractInput) => apiSend<ContractDetail>(ctx, "POST", "/it/contracts", body, true),
  updateContract: (ctx: Ctx, id: number, body: ContractInput) => apiSend<ContractDetail>(ctx, "PATCH", c(id), body),
};
