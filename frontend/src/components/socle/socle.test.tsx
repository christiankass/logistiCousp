import { fireEvent, screen, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { AuditEntry, AppNotification, Workflow, WorkflowOptions } from "@/lib/socle";
import { api, json, profile, renderIn, signIn, type Sent } from "@/test/helpers";
import { AuditLog } from "./AuditLog";
import { NotificationList } from "./NotificationList";
import { WorkflowAdmin } from "./WorkflowAdmin";

const router = { replace: vi.fn(), push: vi.fn() };
vi.mock("@/i18n/navigation", () => ({
  useRouter: () => router,
  usePathname: () => "/notifications",
  Link: ({ href, children, onClick }: { href: string; children: ReactNode; onClick?: () => void }) => (
    <a href={href} onClick={(e) => { e.preventDefault(); onClick?.(); }}>
      {children}
    </a>
  ),
}));

const user = profile(["audit.read", "workflow.manage"], [{ code: "SOC", name: "Socle" }]);
beforeEach(() => signIn(user));
afterEach(() => vi.unstubAllGlobals());

const notification: AppNotification = {
  id: 4, category: "VALIDATION", severity: "ATTENTION", template_key: "request.to_validate", title: "Demande DEM-INSP-2026-000001 à valider",
  body: "Grâce demande du matériel pour Siège Kinshasa.", link: "/requests/1", read_at: null, created_at: "2026-12-04T08:00:00Z",
};

describe("NotificationList", () => {
  it("marque une notification comme lue en l'ouvrant et prévient la cloche", async () => {
    const sent: Sent[] = [];
    const bell = vi.fn();
    window.addEventListener("sigls:notifications", bell);
    vi.stubGlobal("fetch", api(user, { "/notifications": { data: [notification], unread_count: 1, next_cursor: null } }, (s) => {
      sent.push(s);
      return json({ data: { unread_count: 0 } });
    }));
    renderIn("fr", <NotificationList />);

    expect(await screen.findByText("1 notification non lue.")).toBeInTheDocument();
    fireEvent.click(screen.getByText("Demande DEM-INSP-2026-000001 à valider"));
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].url).toMatch(/\/notifications\/4\/read$/);
    expect(await screen.findByText("Tout est lu.")).toBeInTheDocument();
    expect(bell).toHaveBeenCalled();
    window.removeEventListener("sigls:notifications", bell);
  });
});

describe("AuditLog", () => {
  it("shows who changed which field, old and new value", async () => {
    const entry: AuditEntry = {
      id: 9, action: "UPDATE", entity: "logistics_requests", entity_id: 12, organization_code: "INSP", user: { id: 3, full_name: "Serge Logisticien" },
      ip_address: "10.0.0.5", request_id: null, created_at: "2026-12-04T08:00:00Z", changes: [{ field: "status", old: "EN_VALIDATION", new: "APPROUVEE" }],
    };
    vi.stubGlobal("fetch", api(user, {
      "/audit-logs": { data: [entry], next_cursor: null },
      "/audit-logs/options": { data: { entities: ["logistics_requests"], actions: ["INSERT", "UPDATE", "DELETE"], users: [] } },
    }));
    renderIn("en", <AuditLog />);

    expect(await screen.findByText("Serge Logisticien")).toBeInTheDocument();
    expect(screen.getByText("Logistics request #12")).toBeInTheDocument();
    expect(screen.getByText("EN_VALIDATION").tagName).toBe("DEL");
    expect(screen.getByText("APPROUVEE").tagName).toBe("INS");
  });
});

describe("WorkflowAdmin", () => {
  it("ajoute une étape au circuit et envoie les étapes dans l'ordre", async () => {
    const workflow: Workflow = {
      id: 1, organization: { id: 1, code: "INSP" }, document_type: "DEMANDE_LOGISTIQUE", name: "Circuit standard", min_amount: 0, max_amount: 5000,
      is_emergency: false, is_active: true,
      steps: [{ id: 10, step_order: 1, name: "Chef de service", approver_role: "CHEF_SERVICE", scope_resolution: "DIRECTION_DEMANDEUR", sla_hours: null, in_use: true }],
    };
    const options: WorkflowOptions = { organizations: [{ id: 1, code: "INSP", name: "INSP" }], document_types: ["DEMANDE_LOGISTIQUE"], scopes: ["DIRECTION_DEMANDEUR", "ORGANISATION"], roles: ["CHEF_SERVICE", "RESP_LOG"] };
    const sent: Sent[] = [];
    vi.stubGlobal("fetch", api(user, { "/admin/workflows": { data: [workflow] }, "/admin/workflows/options": { data: options } }, (s) => {
      sent.push(s);
      return json({ data: workflow });
    }));
    renderIn("fr", <WorkflowAdmin />);

    expect(await screen.findByText(/De 0,00\s\$US à moins de 5 000,00\s\$US/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Modifier" }));
    expect(screen.getByRole("button", { name: "Retirer" })).toBeDisabled();
    fireEvent.click(screen.getByRole("button", { name: "Ajouter une étape" }));
    fireEvent.change(screen.getByLabelText("Nom de l'étape 2"), { target: { value: "Logistique" } });
    fireEvent.change(screen.getByLabelText("Délai de l'étape 2"), { target: { value: "48" } });
    fireEvent.click(screen.getByRole("button", { name: "Enregistrer" }));
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].method).toBe("PATCH");
    expect(sent[0].body).toEqual({
      name: "Circuit standard", min_amount: 0, max_amount: 5000, is_active: true,
      steps: [
        { id: 10, name: "Chef de service", approver_role: "CHEF_SERVICE", scope_resolution: "DIRECTION_DEMANDEUR", sla_hours: null },
        { name: "Logistique", approver_role: "RESP_LOG", scope_resolution: "ORGANISATION", sla_hours: 48 },
      ],
    });
    expect(await screen.findByText("Circuit « Circuit standard » enregistré.")).toBeInTheDocument();
  });
});
