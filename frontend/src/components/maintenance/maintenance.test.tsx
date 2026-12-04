import { fireEvent, screen, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { TicketDetail as Detail } from "@/lib/maintenance";
import { api, json, profile, renderIn, signIn, type Sent } from "@/test/helpers";
import { TicketDetail } from "./TicketDetail";
import { TicketForm } from "./TicketForm";

const router = { replace: vi.fn(), push: vi.fn() };
vi.mock("@/i18n/navigation", () => ({
  useRouter: () => router,
  usePathname: () => "/maintenance",
  Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
    <a href={href} {...rest}>
      {children}
    </a>
  ),
}));

const user = profile(["maintenance.read", "maintenance.report", "maintenance.manage"], [{ code: "MNT", name: "Maintenance" }]);
const ticket: Detail = {
  id: 5, number: "MNT-INSP-2026-000003", status: "RESOLU", ticket_type: "CORRECTIVE", priority: "NORMALE", description: "Clavier HS",
  organization_id: 1, target: { kind: "ASSET", id: 2, code: "INSP-KIN-SIEGE-EQP-INFO-2026-00001", label: "Ordinateur portable", status: "EN_REPARATION" },
  site: { id: 3, code: "KIN-SIEGE", name: "Siège" }, reported_by: { id: 4, full_name: "Grâce" }, technician: { id: 8, full_name: "Didier Technicien" },
  external_provider: null, created_at: "2026-12-01T08:00:00Z", previous_status: "AFFECTE", status_reason: null, plan: null, scheduled_for: null,
  resolved_at: "2026-12-03T08:00:00Z", resolved_by: { id: 8, full_name: "Didier Technicien" }, validated_by: null,
  resolution_notes: "Clavier remplacé", labor_cost: 25, currency: "USD",
  parts: [{ id: 1, description: "Clavier AZERTY", quantity: 1, unit_cost: 48, total: 48, source: "EXTERNE", warehouse_code: null, lot_number: null }],
  parts_cost: 48, total_cost: 73, technicians: null, warehouses: null,
  can: { assign: false, cancel: false, start: false, hold: false, resume: false, add_part: false, resolve: false, validate: true },
  validation_blocked: false,
};

beforeEach(() => signIn(user));
afterEach(() => vi.unstubAllGlobals());

describe("TicketDetail", () => {
  it("demande un motif pour renvoyer la réparation en atelier, puis l'approuve (RG-45)", async () => {
    const sent: Sent[] = [];
    vi.stubGlobal("fetch", api(user, { "/maintenance/tickets/5": { data: ticket } }, (s) => {
      sent.push(s);
      return json({ data: { ...ticket, status: "VALIDE", can: { ...ticket.can, validate: false } } });
    }));
    renderIn("fr", <TicketDetail id={5} />);

    expect(await screen.findByText(/Pièces 48,00\s\$US \+ main-d'œuvre 25,00\s\$US = 73,00\s\$US/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Renvoyer en atelier" })).toBeDisabled();
    fireEvent.click(screen.getByRole("button", { name: "Approuver" }));
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].url).toMatch(/\/maintenance\/tickets\/5\/validate$/);
    expect(sent[0].body).toEqual({ decision: "APPROUVE" });
    expect(await screen.findByText("Ticket MNT-INSP-2026-000003 : Validé.")).toBeInTheDocument();
  });

  it("explains segregation of duties to the manager who resolved the repair (RG-02)", async () => {
    vi.stubGlobal("fetch", api(user, { "/maintenance/tickets/5": { data: { ...ticket, can: { ...ticket.can, validate: false }, validation_blocked: true } } }));
    renderIn("en", <TicketDetail id={5} />);
    expect(await screen.findByText(/another manager must validate it/)).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Approve" })).not.toBeInTheDocument();
  });
});

describe("TicketForm", () => {
  it("signale la panne d'un équipement ouvert depuis sa fiche", async () => {
    const sent: Sent[] = [];
    vi.stubGlobal("fetch", api(user, { "/assets/2": { data: { id: 2, inventory_number: "INSP-KIN-SIEGE-EQP-INFO-2026-00001", designation: "Ordinateur portable" } } }, (s) => {
      sent.push(s);
      return json({ data: { ...ticket, id: 9, status: "OUVERT" } }, 201);
    }));
    renderIn("fr", <TicketForm assetId={2} />);

    expect(await screen.findByText("INSP-KIN-SIEGE-EQP-INFO-2026-00001")).toBeInTheDocument();
    expect(screen.getByText(/passera « En panne »/)).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Priorité"), { target: { value: "HAUTE" } });
    fireEvent.change(screen.getByLabelText("Description du problème"), { target: { value: "L'écran reste noir" } });
    fireEvent.click(screen.getByRole("button", { name: "Envoyer le signalement" }));
    await waitFor(() => expect(router.push).toHaveBeenCalledWith("/maintenance/9"));
    expect(sent[0].body).toEqual({ asset_id: 2, ticket_type: "CORRECTIVE", priority: "HAUTE", description: "L'écran reste noir" });
    expect(sent[0].headers["Idempotency-Key"]).toBeTruthy();
  });
});
