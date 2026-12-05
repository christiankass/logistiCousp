import { fireEvent, screen, waitFor, within } from "@testing-library/react";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { AdminUser, OrgModules, UserOptions } from "@/lib/admin";
import { api, json, profile, renderIn, signIn, type Sent } from "@/test/helpers";
import { ModuleAdmin } from "./ModuleAdmin";
import { UserAdmin } from "./UserAdmin";

const router = { replace: vi.fn(), push: vi.fn() };
vi.mock("@/i18n/navigation", () => ({
  useRouter: () => router,
  usePathname: () => "/admin/users",
  Link: ({ href, children }: { href: string; children: ReactNode }) => <a href={href}>{children}</a>,
}));

const user = profile(["user.manage", "platform.admin"], [{ code: "SOC", name: "Socle" }]);
beforeEach(() => signIn(user));
afterEach(() => vi.unstubAllGlobals());

const options: UserOptions = {
  organizations: [{ id: 1, code: "INSP", name: "INSP" }], roles: [{ code: "DEMANDEUR", name: "Demandeur" }, { code: "GEST_STOCK", name: "Gestionnaire de stock" }],
  scope_types: ["ORGANISATION", "SITE", "ENTREPOT"], statuses: ["ACTIF", "SUSPENDU", "DESACTIVE"], locales: ["fr", "en"],
  provinces: [], sites: [{ id: 3, organization_id: 1, code: "KIN", name: "Siège Kinshasa" }],
  warehouses: [{ id: 7, organization_id: 1, code: "WH-KIN", name: "Entrepôt central" }, { id: 8, organization_id: 2, code: "WH-COUSP", name: "COUSP" }],
  departments: [], platform_admin: true,
};
const keeper: AdminUser = {
  id: 5, organization: { id: 1, code: "INSP" }, department: null, matricule: null, full_name: "Aline Mbuyi", email: "aline@sigls.local", phone: null,
  preferred_locale: "fr", status: "ACTIF", last_login_at: null, created_at: "2026-12-01T08:00:00Z",
  roles: [{ id: 11, role: { code: "GEST_STOCK", name: "Gestionnaire de stock" }, scope_type: "ENTREPOT", scope_id: 7, scope_label: "Entrepôt central",
    valid_from: "2026-12-01", valid_to: null, current: true, editable: true }],
};

describe("UserAdmin", () => {
  it("crée un compte avec un rôle sur un entrepôt de son organisation", async () => {
    const sent: Sent[] = [];
    vi.stubGlobal("fetch", api(user, { "/admin/users": { data: [keeper] }, "/admin/users/options": { data: options } }, (s) => {
      sent.push(s);
      return json({ data: { ...keeper, id: 6, full_name: "Jean Kabila", email: "jean@sigls.local" } }, 201);
    }));
    renderIn("fr", <UserAdmin />);

    expect(await screen.findByText("Aline Mbuyi")).toBeInTheDocument();
    expect(screen.getByText("Entrepôt central (entrepôt)")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Nouveau compte" }));
    fireEvent.change(screen.getByLabelText("Nom complet"), { target: { value: "Jean Kabila" } });
    fireEvent.change(screen.getByLabelText("Adresse e-mail"), { target: { value: "jean@sigls.local" } });
    fireEvent.change(screen.getByLabelText(/Mot de passe initial/), { target: { value: "motdepasse-2026" } });
    fireEvent.change(screen.getByLabelText("Rôle"), { target: { value: "GEST_STOCK" } });
    fireEvent.change(screen.getByLabelText("Type de périmètre"), { target: { value: "ENTREPOT" } });
    // Seuls les entrepôts de l'organisation choisie sont proposés.
    expect(within(screen.getByLabelText("Périmètre")).getAllByRole("option").map((o) => o.textContent)).toEqual(["WH-KIN – Entrepôt central"]);
    fireEvent.click(screen.getByRole("button", { name: "Créer le compte" }));

    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0].method).toBe("POST");
    expect(sent[0].headers["Idempotency-Key"]).toBeTruthy();
    expect(sent[0].body).toMatchObject({
      organization_id: 1, full_name: "Jean Kabila", email: "jean@sigls.local", password: "motdepasse-2026", preferred_locale: "fr",
      roles: [{ role: "GEST_STOCK", scope_type: "ENTREPOT", scope_id: 7 }],
    });
    expect(await screen.findByText("Compte de Jean Kabila créé.")).toBeInTheDocument();
  });

  it("deactivates an account and removes a role", async () => {
    const sent: Sent[] = [];
    vi.stubGlobal("fetch", api(user, { "/admin/users": { data: [keeper] }, "/admin/users/options": { data: options } }, (s) => {
      sent.push(s);
      return s.method === "DELETE" ? new Response(null, { status: 204 }) : json({ data: { ...keeper, status: "DESACTIVE" } });
    }));
    renderIn("en", <UserAdmin />);

    fireEvent.click(await screen.findByRole("button", { name: "Manage" }));
    const editor = within(screen.getByRole("heading", { name: "Identity and access" }).closest("form")!);
    fireEvent.change(editor.getByLabelText("Status"), { target: { value: "DESACTIVE" } });
    expect(screen.getByText(/signed out of all devices/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0]).toMatchObject({ method: "PATCH", body: { status: "DESACTIVE", full_name: "Aline Mbuyi" } });
    expect(await screen.findByText("Account for Aline Mbuyi saved.")).toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: "Remove" }));
    await waitFor(() => expect(sent).toHaveLength(2));
    expect(sent[1].method).toBe("DELETE");
    expect(sent[1].url).toMatch(/\/admin\/users\/5\/role-scopes\/11$/);
    expect(await screen.findByText("Role removed from Aline Mbuyi.")).toBeInTheDocument();
  });
});

describe("ModuleAdmin", () => {
  it("active un module pour une organisation ; le socle reste verrouillé", async () => {
    const mod = (code: string, name: string, enabled: boolean) => ({ code, name, enabled, enabled_at: enabled ? "2026-11-19T08:00:00Z" : null, locked: code === "SOC" });
    const cousp: OrgModules = { id: 2, code: "COUSP", name: "COUSP", org_type: "COUSP", is_active: true, modules: [mod("SOC", "Socle", true), mod("URG", "Urgences COUSP", false)] };
    const sent: Sent[] = [];
    vi.stubGlobal("fetch", api(user, { "/admin/modules": { data: [cousp] } }, (s) => {
      sent.push(s);
      return json({ data: { ...cousp, modules: [mod("SOC", "Socle", true), mod("URG", "Urgences COUSP", true)] } });
    }));
    renderIn("fr", <ModuleAdmin />);

    expect(await screen.findByLabelText("Socle pour COUSP")).toBeDisabled();
    fireEvent.click(screen.getByLabelText("Urgences COUSP pour COUSP"));
    await waitFor(() => expect(sent).toHaveLength(1));
    expect(sent[0]).toMatchObject({ method: "PATCH", body: { enabled: true } });
    expect(sent[0].url).toMatch(/\/admin\/organizations\/2\/modules\/URG$/);
    expect(await screen.findByText("Urgences COUSP activé pour COUSP.")).toBeInTheDocument();
    expect(screen.getByLabelText("Urgences COUSP pour COUSP")).toBeChecked();
  });
});
