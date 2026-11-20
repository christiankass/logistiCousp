import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import en from "../../../messages/en.json";
import fr from "../../../messages/fr.json";
import { formats } from "@/i18n/formats";
import { saveSession } from "@/lib/auth";
import { MovementForm } from "./MovementForm";
import { StockOverview } from "./StockOverview";

const replace = vi.fn();
// Routeur stable, comme celui de next-intl (sinon les effets se relancent à chaque rendu).
const router = { replace };
vi.mock("@/i18n/navigation", () => ({
  useRouter: () => router,
  usePathname: () => "/stock",
  Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
    <a href={href} {...rest}>
      {children}
    </a>
  ),
}));

const user = {
  id: 1, full_name: "Gestionnaire", email: "g@sigls.local", preferred_locale: "fr" as const,
  organization: { id: 1, code: "INSP", name: "INSP" }, roles: [], modules: [{ code: "STK", name: "Stocks" }],
  capabilities: ["stock.read", "stock.receive", "stock.issue"],
};
const warehouse = {
  id: 3, code: "WH-KIN", name: "Entrepôt central", warehouse_type: "CENTRAL", is_cold_chain: false, is_frozen: false, is_active: true,
  organization: { id: 1, code: "INSP" }, site: { id: 1, code: "KIN", name: "Siège" }, province: { id: 1, code: "KN", name: "Kinshasa" },
  can: { receive: true, issue: true, reverse: false },
};
const product = {
  id: 7, code: "PARA-500", name: "Paracétamol 500 mg", category: { id: 1, code: "MED", name: "Médicaments" },
  unit: { code: "BTE", name: "Boîte" }, is_perishable: true, is_lot_tracked: true, requires_cold_chain: false, requires_qc: false,
  min_shelf_life_days: 0, reference_price: 3.2, currency: "USD", is_active: true, stock: { physical: 210, available: 210 },
};

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status });

function api(routes: Record<string, unknown>, onPost?: (url: string, init: RequestInit) => Response) {
  return vi.fn(async (url: string, init?: RequestInit) => {
    if (init?.method === "POST" && onPost) return onPost(url, init);
    const path = new URL(url).pathname.replace("/api/v1", "");
    if (path === "/me") return json({ data: user });
    return json(routes[path] ?? { data: [] });
  });
}

function renderIn(locale: "fr" | "en", ui: ReactNode) {
  return render(
    <NextIntlClientProvider locale={locale} messages={locale === "fr" ? fr : en} formats={formats} timeZone="Africa/Kinshasa">
      {ui}
    </NextIntlClientProvider>,
  );
}

beforeEach(() => {
  window.localStorage.clear();
  saveSession({ token: "1|abc", expiresAt: new Date(Date.now() + 3600_000).toISOString(), user });
});
afterEach(() => vi.unstubAllGlobals());

describe("StockOverview", () => {
  it("affiche les quantités par entrepôt et l'alerte de seuil", async () => {
    vi.stubGlobal("fetch", api({
      "/warehouses": { data: [warehouse] },
      "/stock/balances": { data: [{
        warehouse: { id: 3, code: "WH-KIN", name: "Entrepôt central" },
        product: { id: 1, code: "GANT-M", name: "Gants nitrile M", unit_code: "BTE" },
        qty_physical: 40, qty_reserved: 0, qty_available: 40, min_qty: 50, alert: "ATTENTION", stock_value: 260, next_expiry: null,
      }] },
    }));
    renderIn("fr", <StockOverview />);

    expect(await screen.findByText("Gants nitrile M")).toBeInTheDocument();
    expect(screen.getByText("Sous le seuil")).toBeInTheDocument();
    expect(screen.getByRole("heading", { name: "Stock par entrepôt" })).toBeInTheDocument();
  });

  it("shows the screen in English", async () => {
    vi.stubGlobal("fetch", api({ "/warehouses": { data: [warehouse] } }));
    renderIn("en", <StockOverview />);

    expect(await screen.findByText("No stock for these criteria.")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "New issue" })).toBeInTheDocument();
  });
});

describe("MovementForm (sortie)", () => {
  it("propose FEFO, exige un motif pour un autre lot et envoie une clé d'idempotence", async () => {
    const posted: { url: string; init: RequestInit }[] = [];
    vi.stubGlobal("fetch", api(
      {
        "/warehouses": { data: [warehouse] },
        "/products": { data: [product], next_cursor: null },
        "/stock/fefo": { data: [
          { lot_id: 11, lot_number: "PARA-2401", expiry_date: "2027-03-01", qty_available: 60 },
          { lot_id: 12, lot_number: "PARA-2407", expiry_date: "2028-01-01", qty_available: 150 },
        ] },
      },
      (url, init) => {
        posted.push({ url, init });
        return json({ data: { movements: [{ id: 99 }] } }, 201);
      },
    ));
    renderIn("fr", <MovementForm kind="issue" />);

    const productSelect = await screen.findByRole("combobox", { name: "Produit" });
    await waitFor(() => expect(screen.getByRole("option", { name: "Paracétamol 500 mg (PARA-500)" })).toBeInTheDocument());
    fireEvent.change(productSelect, { target: { value: "7" } });
    expect(await screen.findByText("Disponible dans cet entrepôt : 210")).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText("Motif de la sortie"), { target: { value: "Mission Mbandaka" } });
    fireEvent.change(screen.getByLabelText(/^Quantité/), { target: { value: "5" } });
    fireEvent.change(screen.getByRole("combobox", { name: "Lot" }), { target: { value: "12" } });
    const deviation = screen.getByLabelText("Le lot PARA-2401 expire en premier : pourquoi en choisir un autre ?");
    fireEvent.change(deviation, { target: { value: "Lot réservé" } });

    fireEvent.click(screen.getByRole("button", { name: "Enregistrer la sortie" }));

    expect(await screen.findByText("1 mouvement enregistré.")).toBeInTheDocument();
    expect(posted[0].url).toMatch(/\/api\/v1\/stock\/issues$/);
    const headers = posted[0].init.headers as Record<string, string>;
    expect(headers["Idempotency-Key"]).toMatch(/^[0-9a-f-]{36}$/);
    expect(JSON.parse(String(posted[0].init.body))).toEqual({
      warehouse_id: 3, reason: "Mission Mbandaka",
      lines: [{ product_id: 7, quantity: 5, lot_id: 12, fefo_deviation_reason: "Lot réservé" }],
    });
  });

  it("shows the translated insufficient-stock message", async () => {
    vi.stubGlobal("fetch", api(
      { "/warehouses": { data: [warehouse] }, "/products": { data: [product], next_cursor: null }, "/stock/fefo": { data: [] } },
      () => json({
        code: "STOCK_INSUFFISANT", title: "Insufficient stock", detail: "The requested quantity exceeds the available stock.",
        errors: [{ field: "lines.0.quantity", code: "STOCK_INSUFFISANT", message: "Paracetamol 500 mg: 0 available, 5 requested at warehouse WH-KIN." }],
      }, 409),
    ));
    renderIn("en", <MovementForm kind="issue" />);

    const productSelect = await screen.findByRole("combobox", { name: "Product" });
    await waitFor(() => expect(screen.getAllByRole("option").length).toBeGreaterThan(1));
    fireEvent.change(productSelect, { target: { value: "7" } });
    fireEvent.change(screen.getByLabelText("Reason for the issue"), { target: { value: "Lab use" } });
    fireEvent.change(screen.getByLabelText(/^Quantity/), { target: { value: "5" } });
    fireEvent.click(screen.getByRole("button", { name: "Record issue" }));

    expect(await screen.findByRole("alert")).toHaveTextContent("Paracetamol 500 mg: 0 available, 5 requested at warehouse WH-KIN.");
  });
});
