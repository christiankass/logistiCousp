// Menu principal de la PWA : un module n'apparaît que s'il est actif pour
// l'organisation de l'utilisateur et que l'un de ses rôles donne le droit
// de le consulter (mêmes règles que les onglets de chaque module).

import type { Profile } from "./auth";

export type MenuIcon =
  | "home" | "requests" | "stock" | "procurement" | "emergency" | "fleet" | "maintenance" | "assets" | "it" | "reports"
  | "users" | "modules" | "workflows" | "audit";
export type MenuItem = { key: string; href: string; icon: MenuIcon; /** Autres chemins qui rendent l'entrée active. */ also?: string[] };
export type MenuGroup = { key: "main" | "operations" | "resources" | "steering" | "admin"; items: MenuItem[] };

const can = (user: Profile, ...caps: string[]) => caps.some((c) => (user.capabilities ?? []).includes(c));
const active = (user: Profile, module: string) => user.modules.some((m) => m.code === module);

/** Groupes du menu, sans les groupes vides. */
export function menuFor(user: Profile): MenuGroup[] {
  const groups: { key: MenuGroup["key"]; items: (MenuItem & { show: boolean })[] }[] = [
    { key: "main", items: [{ key: "home", href: "/", icon: "home", show: true }] },
    {
      key: "operations",
      items: [
        { key: "requests", href: "/requests", icon: "requests", show: active(user, "DEM") && can(user, "request.read") },
        { key: "stock", href: "/stock", icon: "stock", show: active(user, "STK") && can(user, "stock.read") },
        { key: "procurement", href: "/procurement", icon: "procurement", show: active(user, "ACH") && can(user, "purchase.read", "purchase.create", "purchase.receive") },
        { key: "emergencies", href: "/emergencies", icon: "emergency", also: ["/shipments"], show: active(user, "URG") && can(user, "emergency.read") },
      ],
    },
    {
      key: "resources",
      items: [
        { key: "fleet", href: "/fleet", icon: "fleet", show: active(user, "FLT") && can(user, "fleet.read") },
        { key: "maintenance", href: "/maintenance", icon: "maintenance", show: active(user, "MNT") && can(user, "maintenance.read") },
        { key: "assets", href: "/assets", icon: "assets", show: active(user, "PAT") && can(user, "asset.read") },
        // Parc informatique : registre complet avec it.read, sinon « Mon matériel » pour chaque agent.
        { key: "it", href: "/it", icon: "it", show: active(user, "INF") && can(user, "it.read") },
        { key: "myIt", href: "/it/mine", icon: "it", show: active(user, "INF") && !can(user, "it.read") },
      ],
    },
    { key: "steering", items: [{ key: "reports", href: "/reports", icon: "reports", show: active(user, "BI") && can(user, "report.read") }] },
    {
      key: "admin",
      items: [
        { key: "users", href: "/admin/users", icon: "users", show: active(user, "SOC") && can(user, "user.manage") },
        { key: "modules", href: "/admin/modules", icon: "modules", show: active(user, "SOC") && can(user, "platform.admin") },
        { key: "workflows", href: "/admin/workflows", icon: "workflows", show: active(user, "SOC") && can(user, "workflow.manage") },
        { key: "audit", href: "/admin/audit", icon: "audit", show: active(user, "SOC") && can(user, "audit.read") },
      ],
    },
  ];
  return groups
    .map((g) => ({ key: g.key, items: g.items.filter((i) => i.show).map((i): MenuItem => ({ key: i.key, href: i.href, icon: i.icon, also: i.also })) }))
    .filter((g) => g.items.length > 0);
}

/** Vrai si le chemin courant appartient à l'entrée (l'accueil ne correspond qu'à « / »). */
export function isCurrent(item: MenuItem, pathname: string): boolean {
  return [item.href, ...(item.also ?? [])].some((h) => (h === "/" ? pathname === "/" : pathname === h || pathname.startsWith(`${h}/`)));
}
