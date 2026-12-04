import { fireEvent, screen, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { InventoryDetail as Inventory, TransferDetail as Transfer } from "@/lib/stockops";
import { api, json, profile, renderIn, signIn, type Sent } from "@/test/helpers";
import { InventoryDetail } from "./InventoryDetail";
import { TransferDetail } from "./TransferDetail";

const router = { replace: vi.fn(), push: vi.fn() };
vi.mock("@/i18n/navigation", () => ({
  useRouter: () => router,
  usePathname: () => "/stock/transfers",
  Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
    <a href={href} {...rest}>
      {children}
    </a>
  ),
}));

const user = profile(["stock.read", "stock.receive", "inventory.manage", "inventory.validate", "transfer.create", "transfer.validate"], [{ code: "STK", name: "Stocks" }]);
const wh = { id: 1, code: "WH-INSP", name: "Entrepôt central INSP" };

const inventory: Inventory = {
  id: 3, number: "INV-INSP-2026-000001", status: "A_VALIDER", inventory_type: "CIBLE", warehouse: wh, created_by: "Agent", started_at: "2026-12-01T08:00:00Z",
  closed_at: null, notes: null, status_reason: null, submitted_at: "2026-12-02T08:00:00Z", validated_by: null, warehouse_frozen: false,
  totals: { lines: 1, counted: 1, with_variance: 1, value: -2500, abs_value: 2500 }, finance_threshold: 1000,
  lines: [{
    id: 8, product: { id: 4, code: "EPI-FFP2", name: "Masque FFP2", unit_code: "BOITE" }, lot_number: "FFP2-01", expiry_date: null,
    qty_theoretical: 40, qty_counted: 35, variance: -5, variance_value: -2500, unit_cost: 500, variance_reason: "Boîtes abîmées", counted_by: "Agent", counted_at: null,
  }],
  can: { count: false, submit: false, validate: true, cancel: true, finance: false }, validation_blocked: true,
};

const transfer: Transfer = {
  id: 5, number: "TRF-INSP-2026-000001", status: "EXPEDIE", source: { ...wh, organization_code: "INSP" },
  destination: { id: 2, code: "WH-KIN", name: "Entrepôt COUSP", organization_code: "COUSP" }, created_by: "Agent", created_at: "2026-11-28T08:00:00Z",
  shipped_at: "2026-11-28T10:00:00Z", received_at: null, lines_count: 1, late: true, notes: null, status_reason: null, validated_by: "Resp",
  shipped_by: "Resp", received_by: null,
  lines: [{ id: 9, product: { code: "MED-SRO", name: "SRO", unit_code: "SACHET" }, lot_number: "SRO-2310", expiry_date: null, qty_shipped: 100, qty_received: null, discrepancy_reason: null, unit_cost: 1 }],
  can: { submit: false, validate: false, ship: false, receive: true, cancel: false }, validation_blocked: false,
};

beforeEach(() => signIn(user));
afterEach(() => vi.unstubAllGlobals());

describe("InventoryDetail", () => {
  it("annonce le visa financier quand les écarts dépassent le seuil", async () => {
    vi.stubGlobal("fetch", api(user, { "/stock/inventories/3": { data: inventory } }));
    renderIn("fr", <InventoryDetail id={3} />);
    expect(await screen.findByText(/le responsable financier doit valider/)).toBeInTheDocument();
    expect(screen.getByText("Boîtes abîmées")).toBeInTheDocument();
  });
});

describe("TransferDetail", () => {
  it("exige un motif pour un écart à la réception et l'envoie", async () => {
    const sent: Sent[] = [];
    vi.stubGlobal("fetch", api(user, { "/stock/transfers/5": { data: transfer } }, (s) => {
      sent.push(s);
      return json({ data: { ...transfer, status: "RECU_AVEC_ECART", can: { ...transfer.can, receive: false } } });
    }));
    renderIn("en", <TransferDetail id={5} />);

    fireEvent.change(await screen.findByLabelText("Quantity received MED-SRO batch SRO-2310"), { target: { value: "95" } });
    fireEvent.change(screen.getByLabelText("Reason for difference MED-SRO batch SRO-2310"), { target: { value: "Lost in transit" } });
    fireEvent.click(screen.getByRole("button", { name: "Confirm receipt" }));

    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].url).toContain("/stock/transfers/5/receive");
    expect(sent[0].body).toEqual({ lines: [{ line_id: 9, qty_received: 95, discrepancy_reason: "Lost in transit" }] });
    expect(await screen.findByText(/Receipt saved/)).toBeInTheDocument();
  });
});
