import { fireEvent, screen, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { EquipmentDetail as Detail, ItOptions, ItOverview as Overview, LicenseDetail as License, MyEquipment as Mine } from "@/lib/it";
import { menuFor } from "@/lib/menu";
import { api, json, profile, renderIn, signIn, type Sent } from "@/test/helpers";
import { EquipmentDetail } from "./EquipmentDetail";
import { ItOverview } from "./ItOverview";
import { LicenseDetail } from "./LicenseDetail";
import { MyEquipment } from "./MyEquipment";

const router = { replace: vi.fn(), push: vi.fn() };
vi.mock("@/i18n/navigation", () => ({
  useRouter: () => router,
  usePathname: () => "/it",
  Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
    <a href={href} {...rest}>
      {children}
    </a>
  ),
}));

const modules = [{ code: "PAT", name: "Patrimoine" }, { code: "INF", name: "Parc informatique" }, { code: "MNT", name: "Maintenance" }];
const manager = profile(["it.read", "it.manage", "maintenance.report"], modules);
const agent = profile(["maintenance.report"], modules);

const options: ItOptions = {
  organizations: [{ id: 1, code: "INSP", name: "INSP", manage: true }],
  sites: [{ id: 3, code: "KIN-SIEGE", name: "Siège", organization_id: 1, manage: true }],
  departments: [], categories: [{ id: 2, code: "EQP-INFO", name: "Matériel informatique" }],
  users: [{ id: 4, full_name: "Mireille Demandeur", organization_id: 1 }],
  suppliers: [], purchase_orders: [],
  equipment: [{ id: 5, inventory_number: "INSP-KIN-SIEGE-EQP-INFO-2026-00004", designation: "Serveur de fichiers", hostname: "insp-srv-01", it_type: "SERVEUR", organization_id: 1 }],
  types: ["SERVEUR"], criticalities: ["NORMALE", "CRITIQUE"], conditions: ["BON"], license_types: ["ABONNEMENT"], contract_types: ["SUPPORT"],
  currencies: ["USD"], expiry_alert_days: 60,
};

const server: Detail = {
  id: 5, inventory_number: "INSP-KIN-SIEGE-EQP-INFO-2026-00004", designation: "Serveur de fichiers", brand: "Dell", model: "PowerEdge R650",
  serial_number: "DL-1", status: "DISPONIBLE", condition: "BON", it_type: "SERVEUR", hostname: "insp-srv-01", ip_address: "10.10.1.10",
  operating_system: "Windows Server 2022", criticality: "CRITIQUE", warranty_end: "2027-01-17", organization: { id: 1, code: "INSP" },
  site: { id: 3, code: "KIN-SIEGE", name: "Siège" }, location_detail: null, assigned_to: null, category: { id: 2, code: "EQP-INFO", name: "Informatique" },
  department: null, qr_payload: "SIGLS:PAT:INSP-KIN-SIEGE-EQP-INFO-2026-00004", mac_address: null, processor: "Xeon", ram_gb: 64, storage_gb: 4000,
  rack_location: "Baie A", notes: null, acquisition_date: "2025-12-08", acquisition_value: 8900, currency: "USD", funding_source: null,
  commissioning_date: null, useful_life_months: 60, purchase_order: null, current_assignment: null, assignments: [],
  licenses: [{ id: 2, number: "LIC-INSP-2026-000002", name: "Windows Server 2022 Standard", version: "2022", valid_to: null, assigned_at: "2026-12-08T08:00:00Z" }],
  contracts: [{ id: 1, number: "CTI-INSP-2026-000001", title: "Support constructeur", contract_type: "SUPPORT", end_date: "2027-01-17", service_level: "J+1", supplier: "Kin Informatique", is_active: true }],
  tickets: [], can: { edit: true, assign: true, return: false, report: true, manage_licenses: true },
};

beforeEach(() => signIn(manager));
afterEach(() => vi.unstubAllGlobals());

describe("menu", () => {
  it("donne le parc complet au service informatique et « Mon matériel » aux agents", () => {
    const resources = (u: typeof manager) => menuFor(u).find((g) => g.key === "resources")!.items.map((i) => i.href);
    expect(resources(manager)).toContain("/it");
    expect(resources(agent)).toContain("/it/mine");
    expect(resources(agent)).not.toContain("/it");
    expect(menuFor(profile(["it.read"], [{ code: "PAT", name: "Patrimoine" }])).flatMap((g) => g.items).map((i) => i.key)).not.toContain("it");
  });
});

describe("ItOverview", () => {
  it("shows renewals and open faults in English", async () => {
    const overview: Overview = {
      equipment: { total: 8, by_type: [{ it_type: "SERVEUR", count: 1 }], by_status: { AFFECTE: 2, EN_PANNE: 1 }, workstations: 4, infrastructure: 4 },
      open_tickets: 1,
      tickets: [{ id: 9, number: "MNT-INSP-2026-000004", status: "OUVERT", priority: "NORMALE", description: "Paper jams", asset: { id: 7, inventory_number: "X", designation: "Printer", hostname: "insp-prn-02" } }],
      licenses: { active: 4, seats: 37, seats_used: 9 }, contracts_active: 3,
      renewals: [{ kind: "license", id: 3, number: "LIC-INSP-2026-000003", label: "Kaspersky", date: "2026-12-03", expiry: "expired" }],
      alert_days: 60, can: { manage: true },
    };
    vi.stubGlobal("fetch", api(manager, { "/it/overview": { data: overview } }));
    renderIn("en", <ItOverview />);
    expect(await screen.findByText("Kaspersky")).toBeInTheDocument();
    expect(screen.getByText("To renew within 60 days")).toBeInTheDocument();
    expect(screen.getByText("Expired")).toBeInTheDocument();
    expect(screen.getByText("9 / 37")).toBeInTheDocument();
    expect(screen.getByText("insp-prn-02")).toBeInTheDocument();
  });
});

describe("EquipmentDetail", () => {
  it("affiche la fiche technique et attribue le matériel à un agent", async () => {
    const sent: Sent[] = [];
    const assigned: Detail = {
      ...server, status: "AFFECTE", can: { ...server.can, assign: false, return: true },
      current_assignment: { id: 1, document_number: "AFF-INSP-2026-000009", assignee: { id: 4, full_name: "Mireille Demandeur" }, department: null, assigned_at: "2026-12-08T09:00:00Z", returned_at: null, return_condition: null, assigned_by: "Joël" },
    };
    vi.stubGlobal("fetch", api(manager, { "/it/equipment/5": { data: server }, "/it/options": { data: options } }, (s) => {
      sent.push(s);
      return json({ data: assigned });
    }));
    renderIn("fr", <EquipmentDetail id={5} />);

    expect(await screen.findByText("10.10.1.10")).toBeInTheDocument();
    expect(screen.getByText("Windows Server 2022 Standard")).toBeInTheDocument();
    expect(screen.getByText("Support constructeur")).toBeInTheDocument();
    fireEvent.change(await screen.findByLabelText("Agent"), { target: { value: "4" } });
    fireEvent.click(screen.getByRole("button", { name: "Établir le bon d'affectation" }));

    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].url).toMatch(/\/it\/equipment\/5\/assign$/);
    expect(sent[0].headers["Idempotency-Key"]).toBeTruthy();
    expect(await screen.findByText("Matériel attribué : bon AFF-INSP-2026-000009.")).toBeInTheDocument();
  });
});

describe("LicenseDetail", () => {
  it("attribue un poste de licence à un équipement", async () => {
    const sent: Sent[] = [];
    const license: License = {
      id: 1, number: "LIC-INSP-2026-000001", name: "Microsoft 365", publisher: "Microsoft", version: null, license_type: "ABONNEMENT",
      seats: 25, seats_used: 0, valid_from: "2026-01-01", valid_to: "2027-01-01", expiry: "ok", is_active: true,
      organization: { id: 1, code: "INSP" }, supplier: null, cost: null, currency: "USD", license_key: "KEY-1", has_key: true, notes: null,
      purchase_order: null, created_at: "2026-12-01T08:00:00Z", assignments: [], can: { edit: true, assign: true, release: true },
    };
    vi.stubGlobal("fetch", api(manager, { "/it/licenses/1": { data: license }, "/it/options": { data: options } }, (s) => {
      sent.push(s);
      return json({ data: { ...license, seats_used: 1 } });
    }));
    renderIn("fr", <LicenseDetail id={1} />);
    fireEvent.change(await screen.findByLabelText("Équipement"), { target: { value: "5" } });
    fireEvent.click(screen.getByRole("button", { name: "Attribuer un poste" }));
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].url).toMatch(/\/it\/licenses\/1\/assignments$/);
    expect(sent[0].body).toEqual({ asset_id: 5 });
    expect(await screen.findByText("Poste attribué.")).toBeInTheDocument();
  });
});

describe("MyEquipment", () => {
  it("lists the equipment and software of the signed-in staff member", async () => {
    signIn(agent);
    const mine: Mine = {
      equipment: [{ ...server, it_type: "PORTABLE", designation: "Laptop", hostname: "INSP-LT-042", status: "AFFECTE" }],
      licenses: [{ id: 1, name: "Microsoft 365", version: null, publisher: "Microsoft", valid_to: "2027-01-01", expiry: "soon", on_equipment: null }],
      can: { report: true },
    };
    vi.stubGlobal("fetch", api(agent, { "/it/mine": { data: mine } }));
    renderIn("en", <MyEquipment />);
    expect(await screen.findByText("INSP-LT-042")).toBeInTheDocument();
    expect(screen.getByText("Microsoft 365")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Report a fault" })).toHaveAttribute("href", "/maintenance/new?asset=5");
  });
});
