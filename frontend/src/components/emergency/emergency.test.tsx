import { fireEvent, screen, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { EmergencyOptions, OperationDetail as Detail, ShipmentDetail as Shipment } from "@/lib/emergency";
import { api, json, profile, renderIn, signIn, type Sent } from "@/test/helpers";
import { OperationDetail } from "./OperationDetail";
import { ShipmentDetail } from "./ShipmentDetail";

const router = { replace: vi.fn(), push: vi.fn() };
vi.mock("@/i18n/navigation", () => ({
  useRouter: () => router,
  usePathname: () => "/emergencies",
  Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
    <a href={href} {...rest}>
      {children}
    </a>
  ),
}));

const user = profile(["emergency.read", "emergency.manage", "emergency.preempt", "shipment.track"], [{ code: "URG", name: "Urgences" }]);

const operation: Detail = {
  id: 1, code: "URG-2026-CHOLERA-KN", name: "Riposte choléra Kinshasa", hazard: "CHOLERA", status: "ACTIVE",
  organization: { id: 2, code: "COUSP" }, province: { id: 1, code: "KN", name: "Kinshasa" }, zone_description: null,
  coordinator: { id: 5, full_name: "Coordonnateur COUSP" }, started_at: "2026-11-28T08:00:00Z", ended_at: null,
  requests_count: 2, deployed_count: 2, closing_notes: null,
  needs: [{
    id: 3, product: { id: 7, code: "SRO", name: "Sels de réhydratation orale", unit_code: "SACHET" }, qty_needed: 1000, qty_requested: 400,
    qty_approved: 300, qty_shipped: 200, qty_held: 0, coverage: 0.2,
    stock: [{ warehouse_id: 4, warehouse_code: "COUSP-KIN", available: 100, preemptable: 90 }],
  }],
  requests: [], missions: [], shipments: [], team: [], holds: [], next_statuses: ["DESESCALADE", "CLOTUREE"],
  can: { manage: true, contribute: true, mobilize: true, preempt: true, ship: true },
};
const options: EmergencyOptions = { organizations: [], provinces: [], hazards: [], team_roles: [], users: [], products: [], warehouses: [], departments: [], sites: [] };

const shipment: Shipment = {
  id: 9, number: "EXP-COUSP-2026-000001", status: "EN_TRANSIT", request: { id: 11, number: "DEM-COUSP-2026-000002" },
  destination: { code: "KIN-LIMETE", name: "Hôpital de Limete" }, operation: { id: 1, code: "URG-2026-CHOLERA-KN" }, mission: null,
  carrier: "Transco", waybill_number: null, last_location: "Matete", dispatched_at: "2026-12-02T07:00:00Z", delivered_at: null,
  received_by_name: null, created_at: "2026-12-02T06:00:00Z",
  events: [{ id: 1, status: "EN_TRANSIT", location: "Matete", latitude: null, longitude: null, note: null, recorded_by: "Logisticien", occurred_at: "2026-12-02T09:00:00Z" }],
  items: [{ code: "SRO", name: "Sels de réhydratation orale", unit_code: "SACHET", qty_approved: 200, qty_shipped: 200 }],
  can: { track: true },
};

beforeEach(() => signIn(user));
afterEach(() => vi.unstubAllGlobals());

describe("OperationDetail", () => {
  it("préempte du stock et annonce les demandes renvoyées en arbitrage (RG-50)", async () => {
    const sent: Sent[] = [];
    vi.stubGlobal("fetch", api(user, { "/emergencies/1": { data: operation }, "/emergencies/options": { data: options } }, (s) => {
      sent.push(s);
      return json({ data: { held: "150.000", wanted: "150.000", released_requests: ["DEM-COUSP-2026-000001"] } }, 201);
    }));
    renderIn("fr", <OperationDetail id={1} />);

    expect(await screen.findByText(/préemptable sur des demandes ordinaires : 90/)).toBeInTheDocument();
    fireEvent.change(await screen.findByLabelText("Quantité"), { target: { value: "150" } });
    fireEvent.click(screen.getByRole("button", { name: "Préempter" }));
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].url).toMatch(/\/emergencies\/1\/preempt$/);
    expect(sent[0].body).toEqual({ warehouse_id: 4, product_id: 7, quantity: 150 });
    expect(await screen.findByText(/Demandes renvoyées en arbitrage : DEM-COUSP-2026-000001/)).toBeInTheDocument();
  });
});

describe("ShipmentDetail", () => {
  it("requires the receiver and a note to record a delivery with discrepancy", async () => {
    const sent: Sent[] = [];
    vi.stubGlobal("fetch", api(user, { "/shipments/9": { data: shipment } }, (s) => {
      sent.push(s);
      return json({ data: { ...shipment, status: "LIVREE_AVEC_ECART", received_by_name: "Infirmier chef", can: { track: false } } }, 201);
    }));
    renderIn("en", <ShipmentDetail id={9} />);

    expect(await screen.findByText("Transco")).toBeInTheDocument();
    fireEvent.change(await screen.findByLabelText("Step"), { target: { value: "LIVREE_AVEC_ECART" } });
    expect(screen.getByLabelText("Received by")).toBeRequired();
    expect(screen.getByLabelText("Describe the discrepancy or loss")).toBeRequired();
    fireEvent.change(screen.getByLabelText("Received by"), { target: { value: "Infirmier chef" } });
    fireEvent.change(screen.getByLabelText("Describe the discrepancy or loss"), { target: { value: "20 sachets abîmés" } });
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].body).toEqual({ status: "LIVREE_AVEC_ECART", note: "20 sachets abîmés", received_by_name: "Infirmier chef" });
    expect(await screen.findByText("Step “Delivered with discrepancy” saved.")).toBeInTheDocument();
  });
});
