// Appels de l'API du socle : notifications, journal d'audit, circuits de validation.

import { apiGet, apiSend, type Ctx } from "./client";
import { query } from "./stock";

export const NOTIFICATION_CATEGORIES = ["VALIDATION", "ALERTE_STOCK", "PEREMPTION", "MAINTENANCE", "MISSION", "URGENCE", "SYSTEME"] as const;
export type NotificationCategory = (typeof NOTIFICATION_CATEGORIES)[number];
export type Severity = "INFO" | "ATTENTION" | "CRITIQUE";

export type AppNotification = {
  id: number; category: NotificationCategory; severity: Severity; template_key: string; title: string; body: string | null;
  link: string | null; read_at: string | null; created_at: string;
};

export type AuditAction = "INSERT" | "UPDATE" | "DELETE" | "EXPORT" | "SUSPENSION_AUTO";
export type AuditEntry = {
  id: number; action: AuditAction; entity: string; entity_id: number | null; organization_code: string | null;
  user: { id: number; full_name: string } | null; ip_address: string | null; request_id: string | null; created_at: string;
  changes: { field: string; old: unknown; new: unknown }[];
};

export const DOCUMENT_TYPES = ["DEMANDE_LOGISTIQUE", "DEMANDE_ACHAT", "BON_COMMANDE", "AJUSTEMENT_STOCK", "TRANSFERT", "REFORME", "MISSION"] as const;
export type DocumentType = (typeof DOCUMENT_TYPES)[number];
export const SCOPES = ["DIRECTION_DEMANDEUR", "SITE_DEMANDEUR", "PROVINCE_DEMANDEUR", "ENTREPOT_SOURCE", "ORGANISATION"] as const;
export type ScopeResolution = (typeof SCOPES)[number];

export type WorkflowStep = {
  id?: number; step_order?: number; name: string; approver_role: string; scope_resolution: ScopeResolution; sla_hours: number | null; in_use?: boolean;
};
export type Workflow = {
  id: number; organization: { id: number; code: string }; document_type: DocumentType; name: string; min_amount: number;
  max_amount: number | null; is_emergency: boolean; is_active: boolean; steps: WorkflowStep[];
};
export type WorkflowOptions = { organizations: { id: number; code: string; name: string }[]; document_types: DocumentType[]; scopes: ScopeResolution[]; roles: string[] };
export type WorkflowInput = {
  organization_id?: number; document_type?: DocumentType; is_emergency?: boolean; name: string; min_amount: number; max_amount: number | null;
  is_active: boolean; steps: Omit<WorkflowStep, "step_order" | "in_use">[];
};

type Page<T> = { data: T[]; next_cursor: string | null };

export const notificationApi = {
  list: (ctx: Ctx, params: { unread?: 1; category?: string; cursor?: string } = {}) =>
    apiGet<Page<AppNotification> & { unread_count: number }>(ctx, `/notifications${query(params)}`),
  count: (ctx: Ctx) => apiGet<{ unread_count: number }>(ctx, "/notifications/unread-count").then((r) => r.unread_count),
  read: (ctx: Ctx, id: number) => apiSend<{ unread_count: number }>(ctx, "POST", `/notifications/${id}/read`, null),
  readAll: (ctx: Ctx) => apiSend<{ marked: number; unread_count: number }>(ctx, "POST", "/notifications/read-all", null),
};

export const auditApi = {
  list: (ctx: Ctx, params: { entity?: string; entity_id?: string; user_id?: string; action?: string; from?: string; to?: string; cursor?: string }) =>
    apiGet<Page<AuditEntry>>(ctx, `/audit-logs${query(params)}`),
  options: (ctx: Ctx) =>
    apiGet<{ data: { entities: string[]; actions: AuditAction[]; users: { id: number; full_name: string }[] } }>(ctx, "/audit-logs/options").then((r) => r.data),
};

export const workflowApi = {
  list: (ctx: Ctx) => apiGet<{ data: Workflow[] }>(ctx, "/admin/workflows").then((r) => r.data),
  options: (ctx: Ctx) => apiGet<{ data: WorkflowOptions }>(ctx, "/admin/workflows/options").then((r) => r.data),
  create: (ctx: Ctx, body: WorkflowInput) => apiSend<Workflow>(ctx, "POST", "/admin/workflows", body, true),
  update: (ctx: Ctx, id: number, body: Partial<WorkflowInput>) => apiSend<Workflow>(ctx, "PATCH", `/admin/workflows/${id}`, body),
};
