import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import en from "../../../messages/en.json";
import fr from "../../../messages/fr.json";
import { formats } from "@/i18n/formats";
import { saveSession } from "@/lib/auth";
import type { RequestDetail as Detail } from "@/lib/requests";
import { RequestDetail } from "./RequestDetail";
import { RequestForm } from "./RequestForm";
import { RequestList } from "./RequestList";

const replace = vi.fn();
const router = { replace };
vi.mock("@/i18n/navigation", () => ({
  useRouter: () => router,
  usePathname: () => "/requests",
  Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
    <a href={href} {...rest}>
      {children}
    </a>
  ),
}));

const user = {
  id: 1, full_name: "Grâce", email: "log@sigls.local", preferred_locale: "fr" as const,
  organization: { id: 1, code: "INSP", name: "INSP" }, roles: [], modules: [{ code: "DEM", name: "Demandes" }],
  capabilities: ["request.read", "request.create", "request.approve"],
};
const summary = {
  id: 5, number: "DEM-INSP-2026-000005", status: "EN_VALIDATION" as const, priority: "HAUTE" as const, needed_by: "2026-12-10",
  estimated_amount: 180, version: 3, organization: { id: 1, code: "INSP" }, requester: { id: 2, full_name: "Mireille" },
  department: { id: 4, code: "LNR", name: "Laboratoire national" }, destination_site: { id: 1, code: "KIN", name: "Siège" },
  items_count: 2, created_at: "2026-11-25T08:00:00Z", submitted_at: "2026-11-25T08:05:00Z",
};
const detail: Detail = {
  ...summary,
  justification: "Réassort", allow_partial: false, preferred_warehouse: { id: 3, code: "WH-KIN", name: "Entrepôt central" },
  current_step: { id: 2, order: 2, count: 2, is_last: true, role: { code: "RESP_LOG", name: "Responsable logistique" } },
  approved_at: null, closed_at: null, updated_at: "2026-11-25T09:00:00Z",
  items: [{
    id: 51, product: { id: 7, code: "PARA-500", name: "Paracétamol 500 mg", unit_code: "BTE" }, qty_requested: 40, qty_approved: null,
    qty_reserved: 0, qty_shipped: 0, qty_received: 0, source_warehouse: null, comment: null, reservations: [],
  }],
  shipments: [],
  can: { edit: false, submit: false, decide: true, prepare: false, ship: false, receive: false, cancel: false, close: false },
};

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status });

function api(routes: Record<string, unknown>, onSend?: (url: string, init: RequestInit) => Response) {
  return vi.fn(async (url: string, init?: RequestInit) => {
    if (init?.method && init.method !== "GET" && onSend) return onSend(url, init);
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
  replace.mockClear();
  saveSession({ token: "1|abc", expiresAt: new Date(Date.now() + 3600_000).toISOString(), user });
});
afterEach(() => vi.unstubAllGlobals());

describe("RequestList", () => {
  it("affiche les demandes avec leur statut traduit", async () => {
    vi.stubGlobal("fetch", api({ "/requests": { data: [summary], next_cursor: null } }));
    renderIn("fr", <RequestList view="to_approve" />);

    expect(await screen.findByText("DEM-INSP-2026-000005")).toBeInTheDocument();
    expect(screen.getAllByText("En validation").length).toBeGreaterThan(0);
    expect(screen.getByRole("heading", { name: "À valider" })).toBeInTheDocument();
  });

  it("shows the list in English", async () => {
    vi.stubGlobal("fetch", api({ "/requests": { data: [summary], next_cursor: null } }));
    renderIn("en", <RequestList view="all" />);

    expect(await screen.findByText("Laboratoire national")).toBeInTheDocument();
    expect(screen.getAllByText("Under approval").length).toBeGreaterThan(0);
    expect(screen.getByText("High")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "New request" })).toBeInTheDocument();
  });
});

describe("RequestForm", () => {
  it("crée et soumet une demande avec une clé d'idempotence", async () => {
    const sent: { url: string; init: RequestInit }[] = [];
    vi.stubGlobal("fetch", api(
      {
        "/requests/options": { data: {
          departments: [{ id: 4, code: "LNR", name: "Laboratoire national", organization: { id: 1, code: "INSP" }, site_id: 1 }],
          sites: [{ id: 1, code: "KIN", name: "Siège", organization_id: 1 }],
          warehouses: [{ id: 3, code: "WH-KIN", name: "Entrepôt central", organization_id: 1 }],
          priorities: ["NORMALE", "HAUTE", "URGENTE"],
        } },
        "/products": { data: [{ id: 7, code: "PARA-500", name: "Paracétamol 500 mg", unit: { code: "BTE", name: "Boîte" } }], next_cursor: null },
      },
      (url, init) => {
        sent.push({ url, init });
        return json({ data: { ...detail, id: 9 } }, 201);
      },
    ));
    renderIn("fr", <RequestForm />);

    const product = await screen.findByRole("combobox", { name: "Produit" });
    await waitFor(() => expect(screen.getByRole("option", { name: "Paracétamol 500 mg (PARA-500)" })).toBeInTheDocument());
    fireEvent.change(product, { target: { value: "7" } });
    fireEvent.change(screen.getByLabelText(/^Quantité/), { target: { value: "12,5" } });
    fireEvent.click(screen.getByRole("button", { name: "Enregistrer et soumettre" }));

    await waitFor(() => expect(replace).toHaveBeenCalledWith("/requests/9"));
    expect(sent[0].url).toMatch(/\/api\/v1\/requests$/);
    expect((sent[0].init.headers as Record<string, string>)["Idempotency-Key"]).toMatch(/^[0-9a-f-]{36}$/);
    expect(JSON.parse(String(sent[0].init.body))).toMatchObject({
      department_id: 4, destination_site_id: 1, priority: "NORMALE", submit: true,
      items: [{ product_id: 7, qty_requested: 12.5 }],
    });
  });
});

describe("RequestDetail", () => {
  it("approuve à la dernière étape avec l'allocation proposée et la version vue", async () => {
    const sent: { url: string; init: RequestInit }[] = [];
    vi.stubGlobal("fetch", api(
      {
        "/requests/5": { data: detail },
        "/requests/5/history": { data: [] },
        "/requests/5/availability": { data: [{
          item_id: 51, product: { id: 7, code: "PARA-500", name: "Paracétamol 500 mg", unit_code: "BTE" }, qty_requested: 40,
          proposal: { warehouse_id: 3, quantity: 40 },
          warehouses: [{ id: 3, code: "WH-KIN", name: "Entrepôt central", is_frozen: false, qty_available: 80 }],
        }] },
      },
      (url, init) => {
        sent.push({ url, init });
        return json({ data: { ...detail, status: "APPROUVEE", current_step: null, can: { ...detail.can, decide: false } } });
      },
    ));
    renderIn("fr", <RequestDetail id={5} />);

    expect(await screen.findByText("Étape 2 sur 2 : Responsable logistique")).toBeInTheDocument();
    await waitFor(() => expect(screen.getByLabelText("À servir PARA-500")).toHaveValue("40"));
    expect(screen.getByRole("button", { name: "Rejeter" })).toBeDisabled();
    fireEvent.click(screen.getByRole("button", { name: "Approuver" }));

    expect(await screen.findByText("Demande DEM-INSP-2026-000005 : Approuvée.")).toBeInTheDocument();
    expect(sent[0].url).toMatch(/\/api\/v1\/requests\/5\/decisions$/);
    expect((sent[0].init.headers as Record<string, string>)["If-Match"]).toBe('"3"');
    expect(JSON.parse(String(sent[0].init.body))).toEqual({
      decision: "APPROUVE", allow_partial: false, allocation: [{ item_id: 51, warehouse_id: 3, quantity: 40 }],
    });
  });

  it("shows the receipt form in English", async () => {
    const shipped: Detail = {
      ...detail, status: "EXPEDIEE", current_step: null,
      items: [{ ...detail.items[0], qty_approved: 40, qty_shipped: 40 }],
      can: { ...detail.can, decide: false, receive: true },
    };
    vi.stubGlobal("fetch", api({ "/requests/5": { data: shipped }, "/requests/5/history": { data: [] } }));
    renderIn("en", <RequestDetail id={5} />);

    expect(await screen.findByRole("button", { name: "Confirm receipt" })).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Received PARA-500"), { target: { value: "38" } });
    expect(screen.getByLabelText("Reason for the gap")).toBeRequired();
  });
});
