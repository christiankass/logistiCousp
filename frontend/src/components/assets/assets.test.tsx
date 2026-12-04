import { fireEvent, screen, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { AssetDetail as Detail, AssetSummary } from "@/lib/assets";
import { api, json, profile, renderIn, signIn, type Sent } from "@/test/helpers";
import { AssetDetail } from "./AssetDetail";
import { AssetList } from "./AssetList";

const router = { replace: vi.fn(), push: vi.fn() };
vi.mock("@/i18n/navigation", () => ({
  useRouter: () => router,
  usePathname: () => "/assets",
  Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
    <a href={href} {...rest}>
      {children}
    </a>
  ),
}));

const user = profile(["asset.read", "asset.manage", "asset.dispose"], [{ code: "PAT", name: "Patrimoine" }]);
const summary: AssetSummary = {
  id: 5, inventory_number: "INSP-KIN-SIEGE-EQP-INFO-2026-00001", qr_payload: "SIGLS:PAT:INSP-KIN-SIEGE-EQP-INFO-2026-00001",
  designation: "Ordinateur portable", brand: "Dell", model: "Latitude", serial_number: "SN1", status: "DISPONIBLE", condition: "BON",
  organization: { id: 1, code: "INSP" }, category: { id: 2, code: "EQP-INFO", name: "Matériel informatique" },
  site: { id: 3, code: "KIN-SIEGE", name: "Siège" }, department: null, location_detail: null, assigned_to: null,
};
const detail: Detail = {
  ...summary, product_id: null, acquisition_date: "2025-01-10", acquisition_value: 1200, currency: "USD", funding_source: null,
  commissioning_date: null, warranty_end: null, useful_life_months: 60, created_at: "2026-11-01T08:00:00Z",
  current_assignment: null, assignments: [], disposal: null,
  events: [{ type: "CREATION", from_status: null, to_status: "DISPONIBLE", details: {}, by: "Didier", at: "2026-11-01T08:00:00Z" }],
  can: { edit: true, assign: true, return: false, transfer: true, dispose: true, decide_disposal: false },
};
const options = {
  sites: [{ id: 3, code: "KIN-SIEGE", name: "Siège", organization_id: 1, manage: true }],
  departments: [{ id: 8, code: "LNR", name: "Laboratoire national", organization_id: 1 }],
  categories: [], users: [{ id: 4, full_name: "Grâce Demandeur", organization_id: 1 }],
  conditions: ["NEUF", "BON", "MOYEN", "MAUVAIS", "HORS_USAGE"], disposal_modes: ["DESTRUCTION", "VENTE", "DON", "RECYCLAGE"], currencies: ["USD"],
};

beforeEach(() => signIn(user));
afterEach(() => vi.unstubAllGlobals());

describe("AssetList", () => {
  it("affiche le registre en français", async () => {
    vi.stubGlobal("fetch", api(user, { "/assets": { data: [summary], next_cursor: null, can: { create: true } }, "/assets/options": { data: options } }));
    renderIn("fr", <AssetList view="all" />);
    expect(await screen.findByText(summary.inventory_number)).toBeInTheDocument();
    expect(screen.getByRole("heading", { name: "Registre des équipements" })).toBeInTheDocument();
    expect(screen.getAllByText("Disponible").length).toBeGreaterThan(0);
  });

  it("shows the register in English", async () => {
    vi.stubGlobal("fetch", api(user, { "/assets": { data: [summary], next_cursor: null, can: { create: true } }, "/assets/options": { data: options } }));
    renderIn("en", <AssetList view="assigned" />);
    expect(await screen.findByRole("heading", { name: "Assigned equipment" })).toBeInTheDocument();
    expect(await screen.findAllByText("Available")).not.toHaveLength(0);
  });
});

describe("AssetDetail", () => {
  it("établit un bon d'affectation avec une clé d'idempotence", async () => {
    const sent: Sent[] = [];
    const assigned: Detail = {
      ...detail, status: "AFFECTE", can: { ...detail.can, assign: false, return: true },
      current_assignment: { id: 1, document_number: "AFF-INSP-2026-000001", assignee: { id: 4, full_name: "Grâce Demandeur" }, department: null, assigned_at: "2026-11-02T08:00:00Z", returned_at: null, return_condition: null, assigned_by: "Didier" },
    };
    vi.stubGlobal("fetch", api(user, { "/assets/5": { data: detail }, "/assets/options": { data: options } }, (s) => {
      sent.push(s);
      return json({ data: assigned });
    }));
    renderIn("fr", <AssetDetail id={5} />);

    fireEvent.change(await screen.findByLabelText("Personne"), { target: { value: "4" } });
    fireEvent.click(screen.getByRole("button", { name: "Établir le bon d'affectation" }));

    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].url).toMatch(/\/assets\/5\/assign$/);
    expect(sent[0].headers["Idempotency-Key"]).toBeTruthy();
    expect(sent[0].body).toEqual({ assignee_user_id: 4, department_id: null });
    expect(await screen.findByText("Bon AFF-INSP-2026-000001 établi.")).toBeInTheDocument();
  });

  it("asks for a reason before rejecting a disposal", async () => {
    const pending: Detail = {
      ...detail, can: { ...detail.can, dispose: false, decide_disposal: true },
      disposal: { pv_number: "PVR-INSP-2026-000001", reason: "Broken", disposal_mode: "VENTE", residual_value: 50, proposed_by: "Didier", approved_by: null, approved_at: null },
    };
    vi.stubGlobal("fetch", api(user, { "/assets/5": { data: pending }, "/assets/options": { data: options } }));
    renderIn("en", <AssetDetail id={5} />);

    expect(await screen.findByText("Report PVR-INSP-2026-000001")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Reject" })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Approve the disposal" })).toBeEnabled();
  });
});
