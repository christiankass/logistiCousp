// Tableaux de bord (BI, §5.7) et exports CSV / XLSX.

import { API_URL } from "./api";
import { headers, toApiError } from "./auth";
import { apiGet, type Ctx } from "./client";

export const INDICATORS = [
  "stock_availability", "stockout", "expiring_value", "request_satisfaction", "processing_time", "fefo_compliance",
  "fleet_availability", "maintenance_rate",
] as const;
export type IndicatorCode = (typeof INDICATORS)[number];
export const REPORTS = ["indicators", "warehouses", "stock-at-date"] as const;
export type ReportCode = (typeof REPORTS)[number];
export const COST_COMPONENTS = ["purchases", "fuel", "maintenance"] as const;
export type CostComponent = (typeof COST_COMPONENTS)[number];
export const VEHICLE_TYPES = ["BERLINE", "4X4", "PICKUP", "MINIBUS", "CAMION", "MOTO", "AMBULANCE", "BATEAU"] as const;
export type VehicleType = (typeof VEHICLE_TYPES)[number];

export type Indicator = {
  code: IndicatorCode; kind: "rate" | "money" | "days"; currency?: string; value: number | null; target: number | null;
  better: "higher" | "lower"; snapshot: boolean; numerator: number; denominator: number | null;
};
export type WarehouseRow = {
  id: number; code: string; name: string; organization_code: string; references: number; available: number; out: number;
  availability: number | null; stock_value: number; expiring_value: number;
};
export type Summary = {
  period: { from: string; to: string };
  indicators: Indicator[];
  consumption: { vehicle_type: VehicleType; vehicles: number; liters: number; km: number; l_per_100km: number | null }[];
  costs: { component: CostComponent; currency: string; amount: number }[];
  warehouses: WarehouseRow[];
};
type Ref = { id: number; code: string; name: string };
export type DashboardOptions = {
  organizations: Ref[];
  provinces: Ref[];
  sites: (Ref & { organization_id: number; province_id: number })[];
  warehouses: (Ref & { organization_id: number; site_id: number })[];
  departments: (Ref & { organization_id: number })[];
  categories: (Ref & { parent_id: number | null })[];
};
export type Filters = Partial<Record<"from" | "to" | "organization_id" | "province_id" | "site_id" | "warehouse_id" | "department_id" | "category_id", string>>;

const query = (params: Record<string, string | undefined>) => {
  const q = new URLSearchParams(Object.entries(params).filter((e): e is [string, string] => !!e[1])).toString();
  return q ? `?${q}` : "";
};

/** Qualité d'un indicateur par rapport à sa cible : ok, warn (marge) ou danger. */
export function tone(i: Indicator): "ok" | "warn" | "danger" | undefined {
  if (i.value === null || i.target === null) return undefined;
  if (i.better === "higher") return i.value >= i.target ? "ok" : i.value >= i.target - 0.1 ? "warn" : "danger";
  return i.value <= i.target ? "ok" : i.value <= i.target * 2 ? "warn" : "danger";
}

export const biApi = {
  summary: (ctx: Ctx, filters: Filters) => apiGet<{ data: Summary; can: { export: boolean } }>(ctx, `/dashboard/summary${query(filters)}`),
  options: (ctx: Ctx) => apiGet<{ data: DashboardOptions }>(ctx, "/dashboard/options").then((r) => r.data),
  /** Télécharge un export : le fichier est reçu avec le jeton puis enregistré par le navigateur. */
  download: async (ctx: Ctx, code: ReportCode, format: "csv" | "xlsx", filters: Filters, date?: string) => {
    const res = await fetch(`${API_URL}/api/v1/reports/${code}${query({ ...filters, format, date })}`, { headers: headers(ctx.locale, ctx.token), cache: "no-store" });
    if (!res.ok) throw await toApiError(res);
    const name = /filename="([^"]+)"/.exec(res.headers.get("Content-Disposition") ?? "")?.[1] ?? `${code}.${format}`;
    const url = URL.createObjectURL(await res.blob());
    const a = document.createElement("a");
    a.href = url;
    a.download = name;
    a.click();
    URL.revokeObjectURL(url);
    return name;
  },
};
