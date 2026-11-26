import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import en from "../../../messages/en.json";
import fr from "../../../messages/fr.json";
import { formats } from "@/i18n/formats";
import { saveSession } from "@/lib/auth";
import type { PurchaseOrderDetail as OrderDetail, PurchaseRequestDetail as RequestDetail } from "@/lib/procurement";
import { PurchaseOrderDetail } from "./PurchaseOrderDetail";
import { PurchaseRequestDetail } from "./PurchaseRequestDetail";
import { PurchaseRequestList } from "./PurchaseRequestList";

const replace = vi.fn();
const push = vi.fn();
const router = { replace, push };
vi.mock("@/i18n/navigation", () => ({
  useRouter: () => router,
  usePathname: () => "/procurement",
  Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
    <a href={href} {...rest}>
      {children}
    </a>
  ),
}));

const user = {
  id: 1, full_name: "Didier", email: "acheteur@sigls.local", preferred_locale: "fr" as const,
  organization: { id: 1, code: "INSP", name: "INSP" }, roles: [], modules: [{ code: "ACH", name: "Approvisionnement" }],
  capabilities: ["purchase.read", "purchase.create", "purchase.receive"],
};
const summary = {
  id: 9, number: "DA-INSP-2026-000009", status: "BROUILLON" as const, estimated_amount: 100, currency: "USD",
  organization: { id: 1, code: "INSP" }, department: null, origin_request: { id: 5, number: "DEM-INSP-2026-000005" },
  created_by: { id: 3, full_name: "Grâce" }, items_count: 1, quotations_count: 0,
  created_at: "2026-11-25T08:00:00Z", submitted_at: null,
};
const prDetail: RequestDetail = {
  ...summary,
  status: "EN_CONSULTATION",
  justification: "Reliquat", budget_line: null, cancel_reason: null, approved_at: "2026-11-25T09:00:00Z", current_step: null,
  requires_competition: true, min_quotations: 3,
  items: [{ id: 91, product: { id: 7, code: "PARA-500", name: "Paracétamol 500 mg", unit_code: "BTE" }, quantity: 40, estimated_unit_price: 2.5, origin_request_id: 5 }],
  quotations: [{
    id: 4, supplier: { id: 2, code: "MEDIK", name: "Medik SARL" }, total_amount: 95, currency: "USD", delivery_days: 10,
    valid_until: null, is_selected: false, selection_reason: null, received_at: "2026-11-25T10:00:00Z",
  }],
  purchase_orders: [], decisions: [],
  can: { edit: false, submit: false, decide: false, quote: true, order: true, cancel: true },
};
const options = {
  organizations: [{ id: 1, code: "INSP", name: "INSP" }], departments: [], warehouses: [{ id: 3, code: "WH-KIN", name: "Central", organization_id: 1 }],
  suppliers: [{ id: 2, code: "MEDIK", name: "Medik SARL" }, { id: 6, code: "PHARMA", name: "Pharma Congo" }],
  currencies: ["USD"], quotation_threshold: 50, min_quotations: 3,
};
const poDetail: OrderDetail = {
  id: 12, number: "BC-INSP-2026-000001", status: "ENVOYE", total_amount: 100, currency: "USD", organization: { id: 1, code: "INSP" },
  supplier: { id: 6, code: "PHARMA", name: "Pharma Congo" }, delivery_warehouse: { id: 3, code: "WH-KIN", name: "Central" },
  purchase_request: { id: 9, number: "DA-INSP-2026-000009" }, created_by: { id: 1, full_name: "Didier" }, items_count: 1,
  expected_date: null, created_at: "2026-11-25T08:00:00Z", status_reason: null, validated_by: { id: 4, full_name: "Esther" },
  validated_at: "2026-11-25T09:00:00Z", sent_at: "2026-11-25T09:30:00Z", closed_at: null,
  items: [{
    id: 120, product: { id: 7, code: "PARA-500", name: "Paracétamol 500 mg", unit_code: "BTE", is_lot_tracked: true, is_perishable: true, requires_qc: false },
    qty_ordered: 40, qty_received: 0, qty_remaining: 40, unit_price: 2.5,
  }],
  deliveries: [],
  can: { validate: false, send: false, cancel: true, close: false, receive: true },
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
  push.mockClear();
  saveSession({ token: "1|abc", expiresAt: new Date(Date.now() + 3600_000).toISOString(), user });
});
afterEach(() => vi.unstubAllGlobals());

describe("PurchaseRequestList", () => {
  it("montre les brouillons repris des demandes logistiques", async () => {
    vi.stubGlobal("fetch", api({ "/purchase-requests": { data: [summary], next_cursor: null } }));
    renderIn("fr", <PurchaseRequestList view="drafts" />);

    expect(await screen.findByText("DA-INSP-2026-000009")).toBeInTheDocument();
    expect(screen.getByText("Reliquat de DEM-INSP-2026-000005")).toBeInTheDocument();
    expect(screen.getByRole("heading", { name: "Brouillons à reprendre" })).toBeInTheDocument();
  });

  it("shows the list in English", async () => {
    vi.stubGlobal("fetch", api({ "/purchase-requests": { data: [summary], next_cursor: null } }));
    renderIn("en", <PurchaseRequestList view="all" />);

    expect(await screen.findByText("Shortfall of DEM-INSP-2026-000005")).toBeInTheDocument();
    expect(screen.getAllByText("Draft").length).toBeGreaterThan(0);
  });
});

describe("PurchaseRequestDetail", () => {
  it("bloque le bon de commande tant qu'aucune offre n'est retenue au-delà du seuil", async () => {
    vi.stubGlobal("fetch", api({ "/purchase-requests/9": { data: prDetail }, "/purchase-requests/options": { data: options } }));
    renderIn("fr", <PurchaseRequestDetail id={9} />);

    expect(await screen.findByText("Medik SARL")).toBeInTheDocument();
    expect(await screen.findByText(/Retenez une offre, après en avoir comparé au moins 3/)).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Créer le bon de commande" })).not.toBeInTheDocument();
  });

  it("selects a quotation with a reason", async () => {
    const sent: { url: string; body: unknown }[] = [];
    const selected = { ...prDetail, quotations: [{ ...prDetail.quotations[0], is_selected: true, selection_reason: "Cheapest" }] };
    vi.stubGlobal("fetch", api({ "/purchase-requests/9": { data: prDetail }, "/purchase-requests/options": { data: options } }, (url, init) => {
      sent.push({ url, body: JSON.parse(String(init.body)) });
      return json({ data: selected });
    }));
    renderIn("en", <PurchaseRequestDetail id={9} />);

    fireEvent.click(await screen.findByRole("button", { name: "Select" }));
    fireEvent.change(screen.getByLabelText("Reason for the choice"), { target: { value: "Cheapest" } });
    fireEvent.click(screen.getByRole("button", { name: "Select this quotation" }));

    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].url).toMatch(/\/purchase-requests\/9\/quotations\/4\/select$/);
    expect(sent[0].body).toEqual({ reason: "Cheapest" });
    expect(await screen.findByText("The order will go to Medik SARL, whose quotation is selected.")).toBeInTheDocument();
  });
});

describe("PurchaseOrderDetail", () => {
  it("envoie la réception avec le lot et la péremption", async () => {
    const sent: { url: string; init: RequestInit }[] = [];
    vi.stubGlobal("fetch", api({ "/purchase-orders/12": { data: poDetail } }, (url, init) => {
      sent.push({ url, init });
      return json({ data: { ...poDetail, status: "PARTIELLEMENT_RECU" } }, 201);
    }));
    renderIn("fr", <PurchaseOrderDetail id={12} />);

    fireEvent.change(await screen.findByLabelText("Quantité acceptée PARA-500"), { target: { value: "25" } });
    fireEvent.change(screen.getByLabelText("Numéro de lot PARA-500"), { target: { value: "PC-2027" } });
    fireEvent.change(screen.getByLabelText("Date de péremption"), { target: { value: "2027-11-30" } });
    fireEvent.click(screen.getByRole("button", { name: "Valider la réception" }));

    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].url).toMatch(/\/deliveries$/);
    expect((sent[0].init.headers as Record<string, string>)["Idempotency-Key"]).toBeTruthy();
    expect(JSON.parse(String(sent[0].init.body))).toEqual({
      purchase_order_id: 12,
      lines: [{ purchase_order_item_id: 120, quantity: 25, lot_number: "PC-2027", expiry_date: "2027-11-30" }],
    });
    expect(await screen.findByText(/BC-INSP-2026-000001 : Partiellement reçu/)).toBeInTheDocument();
  });
});
