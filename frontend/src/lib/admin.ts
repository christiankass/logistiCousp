// Appels de l'API d'administration : comptes, rôles × périmètres (US-103,
// US-104) et activation des modules par organisation.

import { API_URL } from "./api";
import { headers, toApiError } from "./auth";
import { apiGet, apiSend, type Ctx } from "./client";
import { query } from "./stock";

export const USER_STATUSES = ["ACTIF", "SUSPENDU", "DESACTIVE"] as const;
export type UserStatus = (typeof USER_STATUSES)[number];
export const SCOPE_TYPES = ["PLATEFORME", "ORGANISATION", "PROVINCE", "SITE", "ENTREPOT", "DIRECTION"] as const;
export type ScopeType = (typeof SCOPE_TYPES)[number];

export type RoleScope = {
  id: number; role: { code: string; name: string }; scope_type: ScopeType; scope_id: number | null; scope_label: string | null;
  valid_from: string; valid_to: string | null; current: boolean; editable: boolean;
};
export type AdminUser = {
  id: number; organization: { id: number; code: string }; department: { id: number; code: string; name: string } | null;
  matricule: string | null; full_name: string; email: string; phone: string | null; preferred_locale: "fr" | "en"; status: UserStatus;
  /** INACTIVITE : suspension automatique après 90 jours sans connexion (RG-05). */
  status_reason?: "INACTIVITE" | "ADMINISTRATEUR" | null;
  /** Mot de passe provisoire, à changer à la prochaine connexion. */
  must_change_password?: boolean;
  last_login_at: string | null; created_at: string; roles: RoleScope[];
};
export type Place = { id: number; organization_id: number; code: string; name: string };
export type UserOptions = {
  organizations: { id: number; code: string; name: string }[]; roles: { code: string; name: string }[]; scope_types: ScopeType[];
  statuses: UserStatus[]; locales: ("fr" | "en")[]; provinces: { id: number; code: string; name: string }[];
  sites: Place[]; warehouses: Place[]; departments: Place[]; platform_admin: boolean;
};
export type RoleInput = { role: string; scope_type: ScopeType; scope_id: number | null; valid_from?: string | null; valid_to?: string | null };
export type UserInput = {
  organization_id: number; full_name: string; email: string; password: string; matricule?: string | null; phone?: string | null;
  department_id?: number | null; preferred_locale: "fr" | "en"; roles?: RoleInput[];
};
export type UserPatch = Partial<Omit<UserInput, "organization_id" | "roles">> & { status?: UserStatus };

export type OrgModules = {
  id: number; code: string; name: string; org_type: string; is_active: boolean;
  modules: { code: string; name: string; enabled: boolean; enabled_at: string | null; locked: boolean }[];
};

/** Choix possibles pour un périmètre, selon son type et l'organisation du compte. */
export function scopeChoices(options: UserOptions, type: ScopeType, orgId: number): { id: number; label: string }[] {
  const inOrg = (list: Place[]) => list.filter((p) => p.organization_id === orgId).map((p) => ({ id: p.id, label: `${p.code} – ${p.name}` }));
  switch (type) {
    case "ORGANISATION":
      return options.organizations.map((o) => ({ id: o.id, label: o.code }));
    case "PROVINCE":
      return options.provinces.map((p) => ({ id: p.id, label: p.name }));
    case "SITE":
      return inOrg(options.sites);
    case "ENTREPOT":
      return inOrg(options.warehouses);
    case "DIRECTION":
      return inOrg(options.departments);
    default:
      return [];
  }
}

export const userApi = {
  list: (ctx: Ctx, params: { organization_id?: string; status?: string; role?: string; q?: string } = {}) =>
    apiGet<{ data: AdminUser[] }>(ctx, `/admin/users${query(params)}`).then((r) => r.data),
  options: (ctx: Ctx) => apiGet<{ data: UserOptions }>(ctx, "/admin/users/options").then((r) => r.data),
  create: (ctx: Ctx, body: UserInput) => apiSend<AdminUser>(ctx, "POST", "/admin/users", body, true),
  update: (ctx: Ctx, id: number, body: UserPatch) => apiSend<AdminUser>(ctx, "PATCH", `/admin/users/${id}`, body),
  grant: (ctx: Ctx, id: number, body: RoleInput) => apiSend<AdminUser>(ctx, "POST", `/admin/users/${id}/role-scopes`, body),
  revoke: async (ctx: Ctx, id: number, roleScopeId: number): Promise<void> => {
    const res = await fetch(`${API_URL}/api/v1/admin/users/${id}/role-scopes/${roleScopeId}`, { method: "DELETE", headers: headers(ctx.locale, ctx.token) });
    if (!res.ok) throw await toApiError(res);
  },
};

export const moduleApi = {
  list: (ctx: Ctx) => apiGet<{ data: OrgModules[] }>(ctx, "/admin/modules").then((r) => r.data),
  set: (ctx: Ctx, orgId: number, code: string, enabled: boolean) => apiSend<OrgModules>(ctx, "PATCH", `/admin/organizations/${orgId}/modules/${code}`, { enabled }),
};
