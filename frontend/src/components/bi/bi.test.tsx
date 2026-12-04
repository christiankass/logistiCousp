import { fireEvent, screen, waitFor, within } from "@testing-library/react";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { DashboardOptions, Summary } from "@/lib/bi";
import { api, profile, renderIn, signIn } from "@/test/helpers";
import { ReportsDashboard } from "./ReportsDashboard";

const router = { replace: vi.fn(), push: vi.fn() };
vi.mock("@/i18n/navigation", () => ({
  useRouter: () => router,
  usePathname: () => "/reports",
  Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
    <a href={href} {...rest}>
      {children}
    </a>
  ),
}));

const user = profile(["report.read", "report.export"], [{ code: "BI", name: "Tableaux de bord" }]);
const options: DashboardOptions = {
  organizations: [{ id: 1, code: "INSP", name: "INSP" }], provinces: [], sites: [],
  warehouses: [{ id: 4, code: "WH-KIN", name: "Entrepôt central", organization_id: 1, site_id: 2 }], departments: [], categories: [],
};
const summary: Summary = {
  period: { from: "2026-09-06", to: "2026-12-04" },
  indicators: [
    { code: "stock_availability", kind: "rate", value: 0.8, target: 0.95, better: "higher", snapshot: true, numerator: 8, denominator: 10 },
    { code: "processing_time", kind: "days", value: 3.5, target: 5, better: "lower", snapshot: false, numerator: 4, denominator: null },
    { code: "fleet_availability", kind: "rate", value: null, target: 0.8, better: "higher", snapshot: true, numerator: 0, denominator: 0 },
  ],
  consumption: [], costs: [{ component: "fuel", currency: "USD", amount: 120 }],
  warehouses: [{ id: 4, code: "WH-KIN", name: "Entrepôt central", organization_code: "INSP", references: 10, available: 8, out: 2, availability: 0.8, stock_value: 1500, expiring_value: 60 }],
};

beforeEach(() => signIn(user));
afterEach(() => vi.unstubAllGlobals());

describe("ReportsDashboard", () => {
  it("affiche les indicateurs face à leur cible et télécharge un export filtré", async () => {
    const calls: string[] = [];
    const base = api(user, { "/dashboard/summary": { data: summary, can: { export: true } }, "/dashboard/options": { data: options } });
    vi.stubGlobal("fetch", (url: string, init?: RequestInit) => {
      calls.push(String(url));
      return base(url, init);
    });
    vi.stubGlobal("URL", Object.assign(URL, { createObjectURL: vi.fn(() => "blob:x"), revokeObjectURL: vi.fn() }));
    renderIn("fr", <ReportsDashboard />);

    const tile = await screen.findByRole("region", { name: "Disponibilité du stock" });
    expect(within(tile).getByText("Hors cible")).toBeInTheDocument();
    expect(within(tile).getByText("8 référence(s) disponible(s) sur 10")).toBeInTheDocument();
    expect(within(screen.getByRole("region", { name: "Délai moyen de traitement" })).getByText("Atteint")).toBeInTheDocument();
    expect(within(screen.getByRole("region", { name: "Disponibilité du parc" })).getByText("Pas de données")).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText("Entrepôt"), { target: { value: "4" } });
    fireEvent.click(screen.getByRole("button", { name: "Appliquer" }));
    await waitFor(() => expect(calls.some((c) => c.includes("/dashboard/summary?") && c.includes("warehouse_id=4"))).toBe(true));

    fireEvent.click(screen.getByRole("button", { name: "Télécharger Stock par entrepôt au format Excel" }));
    expect(await screen.findByText("Fichier warehouses.xlsx téléchargé.")).toBeInTheDocument();
    const exportCall = calls.find((c) => c.includes("/reports/warehouses"))!;
    expect(exportCall).toContain("format=xlsx");
    expect(exportCall).toContain("warehouse_id=4");
  });
});
