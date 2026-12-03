import { fireEvent, screen, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { MissionDetail as Detail, VehicleDetail as VDetail } from "@/lib/fleet";
import { api, json, profile, renderIn, signIn, type Sent } from "@/test/helpers";
import { MissionDetail } from "./MissionDetail";
import { VehicleDetail } from "./VehicleDetail";

const router = { replace: vi.fn(), push: vi.fn() };
vi.mock("@/i18n/navigation", () => ({
  useRouter: () => router,
  usePathname: () => "/fleet",
  Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
    <a href={href} {...rest}>
      {children}
    </a>
  ),
}));

const user = profile(["fleet.read", "fleet.manage", "mission.plan", "fuel.record"], [{ code: "FLT", name: "Parc" }]);
const mission: Detail = {
  id: 7, number: "MIS-INSP-2026-000001", status: "DEMANDEE", purpose: "Supervision", destination: "Matadi", organization_id: 1,
  origin_site: { id: 3, code: "KIN-SIEGE", name: "Siège" }, requested_by: { id: 4, full_name: "Grâce" }, vehicle: null, driver: null,
  planned_start: "2026-12-05T06:00:00Z", planned_end: "2026-12-06T17:00:00Z", emergency_operation_id: null,
  status_reason: null, odometer_start: null, odometer_end: null, odometer_note: null, distance_km: null, fuel_start_l: null, fuel_end_l: null,
  departed_at: null, returned_at: null, created_at: "2026-12-03T08:00:00Z", vehicle_odometer_km: null, fuel_records: [],
  candidates: {
    vehicles: [
      { id: 1, plate_number: "1234AB01", label: "Toyota Land Cruiser", vehicle_type: "4X4", status: "DISPONIBLE", missing_documents: [], unavailable: null },
      { id: 2, plate_number: "5678CD01", label: "Toyota Hilux", vehicle_type: "PICKUP", status: "DISPONIBLE", missing_documents: ["ASSURANCE"], unavailable: "DOCUMENTS" },
    ],
    drivers: [{ id: 9, full_name: "Jean Chauffeur", license_valid_to: "2028-01-01", unavailable: null }],
  },
  can: { plan: true, reject: true, cancel: true, start: false, finish: false, close: false, record_fuel: false },
};
const vehicle: VDetail = {
  id: 1, organization_id: 1, plate_number: "1234AB01", brand: "Toyota", model: "Land Cruiser", vehicle_type: "4X4", fuel_type: "DIESEL",
  status: "DISPONIBLE", current_odometer_km: 87450, tank_capacity_l: 90, chassis_number: null, site: { id: 3, code: "KIN-SIEGE", name: "Siège" },
  documents_valid_to: { ASSURANCE: "2027-06-01" }, missing_documents: [], available_for_missions: true, documents: [], missions: [],
  fuel_records: [], average_l_per_100km: 14, can: { edit: true, record_fuel: true },
};

beforeEach(() => signIn(user));
afterEach(() => vi.unstubAllGlobals());

describe("MissionDetail", () => {
  it("propose les véhicules et signale ceux dont les documents ont expiré (RG-44)", async () => {
    const sent: Sent[] = [];
    vi.stubGlobal("fetch", api(user, { "/missions/7": { data: mission } }, (s) => {
      sent.push(s);
      return json({ data: { ...mission, status: "PLANIFIEE", can: { ...mission.can, plan: false } } });
    }));
    renderIn("fr", <MissionDetail id={7} />);

    const expired = await screen.findByRole("option", { name: "5678CD01 · Toyota Hilux (documents expirés)" });
    expect(expired).toBeDisabled();
    fireEvent.change(screen.getByLabelText("Véhicule"), { target: { value: "1" } });
    fireEvent.change(screen.getByLabelText("Chauffeur"), { target: { value: "9" } });
    fireEvent.click(screen.getByRole("button", { name: "Planifier" }));
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].url).toMatch(/\/missions\/7\/plan$/);
    expect(sent[0].body).toEqual({ vehicle_id: 1, driver_id: 9 });
    expect(await screen.findByText("Mission MIS-INSP-2026-000001 : Planifiée.")).toBeInTheDocument();
  });
});

describe("VehicleDetail", () => {
  it("warns about a fuel consumption anomaly (RG-43)", async () => {
    vi.stubGlobal("fetch", api(user, { "/vehicles/1": { data: vehicle } }, () => json({ data: { id: 5, anomaly: { consumption: 22, average: 14, deviation: 0.57 } } }, 201)));
    renderIn("en", <VehicleDetail id={1} />);

    fireEvent.change(await screen.findByLabelText("Litres"), { target: { value: "88" } });
    fireEvent.change(screen.getByLabelText("Odometer (km)"), { target: { value: "87850" } });
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    expect(await screen.findByText(/consumption \(22 L\/100 km\) is more than 30% off the vehicle's average \(14 L\/100 km\)/)).toBeInTheDocument();
  });
});
