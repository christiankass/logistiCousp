// Accueil : les tâches qui attendent l'utilisateur (validations, réceptions,
// alertes…) et les raccourcis vers les actions courantes. Chaque élément
// n'apparaît que si le module est actif et si un rôle de l'utilisateur le
// permet ; les nombres viennent des vues filtrées existantes de chaque module.

import type { Profile } from "./auth";
import { apiGet, type Ctx } from "./client";
import type { IconName } from "@/components/shell/Icon";

type Page = { data: unknown[]; next_cursor?: string | null };
type Count = { count: number; more: boolean };

/** Plafond de comptage : au-delà, l'accueil affiche « 50+ ». */
export const COUNT_LIMIT = 50;

const can = (user: Profile, ...caps: string[]) => caps.some((c) => (user.capabilities ?? []).includes(c));
const active = (user: Profile, module: string) => user.modules.some((m) => m.code === module);
const hasRole = (user: Profile, role: string) => user.roles.some((r) => r.code === role);

const paged = (path: string) => async (ctx: Ctx): Promise<Count> => {
  const r = await apiGet<Page>(ctx, `${path}${path.includes("?") ? "&" : "?"}limit=${COUNT_LIMIT}`);
  return { count: r.data.length, more: !!r.next_cursor };
};
const all = (path: string, keep: (row: Record<string, unknown>) => boolean = () => true) => async (ctx: Ctx): Promise<Count> => {
  const r = await apiGet<Page>(ctx, path);
  return { count: (r.data as Record<string, unknown>[]).filter(keep).length, more: false };
};

/** Vue d'ensemble du parc informatique, lue une seule fois pour ses deux tâches. */
let itOverview: { token: string; at: number; data: Promise<{ data: { renewals: unknown[]; open_tickets: number } }> } | null = null;
const fromItOverview = (pick: (o: { renewals: unknown[]; open_tickets: number }) => number) => async (ctx: Ctx): Promise<Count> => {
  if (!itOverview || itOverview.token !== ctx.token || Date.now() - itOverview.at > 10_000) {
    itOverview = { token: ctx.token, at: Date.now(), data: apiGet(ctx, "/it/overview") };
  }
  return { count: pick((await itOverview.data).data), more: false };
};

export type TaskDef = {
  key: string;
  href: string;
  icon: IconName;
  /** danger : à traiter en priorité (alerte de stock, urgence en cours). */
  tone?: "danger";
  show: (user: Profile) => boolean;
  load: (ctx: Ctx) => Promise<Count>;
};

export const TASKS: TaskDef[] = [
  { key: "activeEmergencies", href: "/emergencies", icon: "emergency", tone: "danger",
    show: (u) => active(u, "URG") && can(u, "emergency.read"), load: all("/emergencies?status=ACTIVE") },
  { key: "stockAlerts", href: "/stock", icon: "alert", tone: "danger",
    show: (u) => active(u, "STK") && can(u, "stock.read"), load: all("/stock/balances?by=product", (b) => b.alert !== null && b.alert !== undefined) },
  { key: "requestsToApprove", href: "/requests?view=to_approve", icon: "requests",
    show: (u) => active(u, "DEM") && can(u, "request.approve"), load: paged("/requests?view=to_approve") },
  { key: "requestsToExecute", href: "/requests?view=to_execute", icon: "stock",
    show: (u) => active(u, "DEM") && can(u, "request.execute"), load: paged("/requests?view=to_execute") },
  { key: "purchaseToApprove", href: "/procurement?view=to_approve", icon: "procurement",
    show: (u) => active(u, "ACH") && can(u, "purchase.approve"), load: paged("/purchase-requests?view=to_approve") },
  { key: "purchaseToOrder", href: "/procurement?view=to_order", icon: "procurement",
    show: (u) => active(u, "ACH") && can(u, "purchase.create"), load: paged("/purchase-requests?view=to_order") },
  { key: "ordersToValidate", href: "/procurement/orders?view=to_validate", icon: "procurement",
    show: (u) => active(u, "ACH") && can(u, "purchase.validate"), load: paged("/purchase-orders?view=to_validate") },
  { key: "ordersToReceive", href: "/procurement/orders?view=to_receive", icon: "stock",
    show: (u) => active(u, "ACH") && can(u, "purchase.receive"), load: paged("/purchase-orders?view=to_receive") },
  { key: "transfersToValidate", href: "/stock/transfers?view=to_validate", icon: "stock",
    show: (u) => active(u, "STK") && can(u, "transfer.validate"), load: all("/stock/transfers?view=to_validate") },
  { key: "transfersIncoming", href: "/stock/transfers?view=incoming", icon: "stock",
    show: (u) => active(u, "STK") && can(u, "stock.receive"), load: all("/stock/transfers?view=incoming") },
  { key: "inventoriesToValidate", href: "/stock/inventories", icon: "audit",
    show: (u) => active(u, "STK") && can(u, "inventory.validate"), load: all("/stock/inventories?status=A_VALIDER") },
  { key: "ticketsAssigned", href: "/maintenance?view=assigned", icon: "maintenance",
    show: (u) => active(u, "MNT") && (can(u, "maintenance.work") || hasRole(u, "TECHNICIEN")), load: paged("/maintenance/tickets?view=assigned") },
  { key: "ticketsToValidate", href: "/maintenance?view=to_validate", icon: "maintenance",
    show: (u) => active(u, "MNT") && can(u, "maintenance.manage"), load: paged("/maintenance/tickets?view=to_validate") },
  { key: "missionsToPlan", href: "/fleet?view=to_plan", icon: "fleet",
    show: (u) => active(u, "FLT") && can(u, "mission.plan"), load: paged("/missions?view=to_plan") },
  { key: "missionsDriving", href: "/fleet?view=driving", icon: "fleet",
    show: (u) => active(u, "FLT") && hasRole(u, "CHAUFFEUR"), load: paged("/missions?view=driving") },
  { key: "disposalsToApprove", href: "/assets?view=disposals", icon: "assets",
    show: (u) => active(u, "PAT") && can(u, "asset.dispose.approve"), load: paged("/assets?view=disposals") },
  { key: "itRenewals", href: "/it", icon: "it",
    show: (u) => active(u, "INF") && can(u, "it.manage"), load: fromItOverview((o) => o.renewals.length) },
  { key: "itFaults", href: "/it", icon: "maintenance",
    show: (u) => active(u, "INF") && can(u, "it.manage"), load: fromItOverview((o) => o.open_tickets) },
];

export type ShortcutDef = { key: string; href: string; icon: IconName; show: (user: Profile) => boolean };

export const SHORTCUTS: ShortcutDef[] = [
  { key: "newRequest", href: "/requests/new", icon: "requests", show: (u) => active(u, "DEM") && can(u, "request.create") },
  { key: "stockIssue", href: "/stock/issue", icon: "stock", show: (u) => active(u, "STK") && can(u, "stock.issue") },
  { key: "stockReceipt", href: "/stock/receipt", icon: "stock", show: (u) => active(u, "STK") && can(u, "stock.receive") },
  { key: "newPurchase", href: "/procurement/new", icon: "procurement", show: (u) => active(u, "ACH") && can(u, "purchase.create") },
  { key: "newMission", href: "/fleet/missions/new", icon: "fleet", show: (u) => active(u, "FLT") && can(u, "mission.request") },
  { key: "reportFault", href: "/maintenance/new", icon: "maintenance", show: (u) => active(u, "MNT") && can(u, "maintenance.report") },
  { key: "myEquipment", href: "/it/mine", icon: "it", show: (u) => active(u, "INF") },
  { key: "newOperation", href: "/emergencies/new", icon: "emergency", show: (u) => active(u, "URG") && can(u, "emergency.manage") },
];
