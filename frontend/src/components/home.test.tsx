import { fireEvent, screen, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { menuFor, isCurrent } from "@/lib/menu";
import { api, profile, renderIn, signIn } from "@/test/helpers";
import { Dashboard } from "./Dashboard";
import { AppShell } from "./shell/AppShell";

const router = { replace: vi.fn(), push: vi.fn() };
let pathname = "/";
vi.mock("@/i18n/navigation", () => ({
  useRouter: () => router,
  usePathname: () => pathname,
  Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
    <a href={href} {...rest}>
      {children}
    </a>
  ),
}));

const modules = ["DEM", "STK", "ACH", "BI", "SOC"].map((code) => ({ code, name: code }));

beforeEach(() => {
  pathname = "/";
  router.replace.mockReset();
});
afterEach(() => vi.unstubAllGlobals());

describe("menuFor", () => {
  it("ne montre que les modules actifs et autorisés, sans groupe vide", () => {
    const groups = menuFor(profile(["request.read", "stock.read", "fleet.read"], modules));
    expect(groups.map((g) => g.key)).toEqual(["main", "operations"]);
    expect(groups[1]!.items.map((i) => i.key)).toEqual(["requests", "stock"]);
  });

  it("donne l'administration selon les droits du socle", () => {
    const admin = menuFor(profile(["user.manage", "audit.read"], modules)).find((g) => g.key === "admin")!;
    expect(admin.items.map((i) => i.key)).toEqual(["users", "audit"]);
  });

  it("marque l'entrée courante, y compris les sous-pages et chemins associés", () => {
    const item = { key: "emergencies", href: "/emergencies", icon: "emergency" as const, also: ["/shipments"] };
    expect(isCurrent(item, "/emergencies/3")).toBe(true);
    expect(isCurrent(item, "/shipments")).toBe(true);
    expect(isCurrent({ key: "home", href: "/", icon: "home" }, "/stock")).toBe(false);
  });
});

describe("Dashboard", () => {
  it("affiche les tâches en attente, les raccourcis et les indicateurs clés", async () => {
    const user = profile(["request.read", "request.approve", "request.create", "stock.read", "report.read"], modules);
    signIn(user);
    const fetch = api(user, {
      "/requests?view=to_approve&limit=50": { data: [{ id: 1 }, { id: 2 }], next_cursor: null },
      "/stock/balances?by=product": { data: [{ alert: "CRITIQUE" }, { alert: null }] },
      "/dashboard/summary": {
        data: { period: { from: "2026-09-01", to: "2026-12-01" }, consumption: [], costs: [], warehouses: [],
          indicators: [{ code: "stock_availability", kind: "rate", value: 0.9, target: 0.95, better: "higher", snapshot: true, numerator: 9, denominator: 10 }] },
        can: { export: false },
      },
    });
    vi.stubGlobal("fetch", fetch);
    renderIn("fr", <Dashboard />);

    expect(await screen.findByText("demandes logistiques à valider")).toBeInTheDocument();
    expect(screen.getByText("demandes logistiques à valider").closest("a")).toHaveAttribute("href", "/requests?view=to_approve");
    expect(screen.getByText("produit sous le seuil d'alerte")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: /Nouvelle demande/ })).toHaveAttribute("href", "/requests/new");
    expect(await screen.findByText("Disponibilité du stock")).toBeInTheDocument();
  });

  it("indique en anglais quand rien n'attend l'utilisateur", async () => {
    const user = profile(["request.read", "request.approve"], modules);
    signIn(user);
    vi.stubGlobal("fetch", api(user, { "/requests?view=to_approve&limit=50": { data: [], next_cursor: null } }));
    renderIn("en", <Dashboard />);
    expect(await screen.findByText("Nothing pending")).toBeInTheDocument();
  });
});

describe("AppShell", () => {
  it("affiche le menu du compte et déconnecte", async () => {
    const user = profile(["request.read"], modules);
    signIn(user);
    const fetch = api(user, {}, () => new Response("{}", { status: 200 }));
    vi.stubGlobal("fetch", fetch);
    renderIn("fr", <AppShell><p>contenu</p></AppShell>);

    expect(await screen.findByRole("link", { name: "Demandes logistiques" })).toHaveAttribute("href", "/requests");
    fireEvent.click(screen.getByRole("button", { name: /Mon compte/ }));
    fireEvent.click(screen.getByRole("menuitem", { name: /Se déconnecter/ }));
    await waitFor(() => expect(router.replace).toHaveBeenCalledWith("/login"));
    expect(window.localStorage.getItem("sigls.session")).toBeNull();
  });

  it("n'affiche pas le menu sur la page de connexion", () => {
    pathname = "/login";
    renderIn("en", <AppShell><p>login</p></AppShell>);
    expect(screen.queryByRole("complementary")).toBeNull();
    expect(screen.getByText("login")).toBeInTheDocument();
  });
});
