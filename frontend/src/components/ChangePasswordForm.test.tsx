import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import en from "../../messages/en.json";
import fr from "../../messages/fr.json";
import { formats } from "@/i18n/formats";
import { loadSession, saveSession } from "@/lib/auth";
import { ChangePasswordForm } from "./ChangePasswordForm";

const replace = vi.fn();
const router = { replace };
vi.mock("@/i18n/navigation", () => ({
  useRouter: () => router,
  Link: ({ href, children, className }: { href: string; children: ReactNode; className?: string }) => (
    <a href={href} className={className}>{children}</a>
  ),
}));

const user = {
  id: 1, full_name: "Aline", email: "aline@sigls.local", preferred_locale: "fr" as const,
  organization: { id: 1, code: "INSP", name: "INSP" }, roles: [], modules: [], must_change_password: true,
};

function renderIn(locale: "fr" | "en") {
  return render(
    <NextIntlClientProvider locale={locale} messages={locale === "fr" ? fr : en} formats={formats} timeZone="Africa/Kinshasa">
      <ChangePasswordForm />
    </NextIntlClientProvider>,
  );
}

function fill(current: string, password: string, confirmation = password) {
  fireEvent.change(screen.getByLabelText(/actuel|current/i), { target: { value: current } });
  fireEvent.change(screen.getByLabelText(/^(nouveau mot de passe|new password)$/i), { target: { value: password } });
  fireEvent.change(screen.getByLabelText(/confirm/i), { target: { value: confirmation } });
}

beforeEach(() => {
  window.localStorage.clear();
  replace.mockReset();
  saveSession({ token: "1|abc", expiresAt: new Date(Date.now() + 3600_000).toISOString(), user });
});
afterEach(() => vi.unstubAllGlobals());

describe("ChangePasswordForm", () => {
  it("impose le changement d'un mot de passe provisoire puis ouvre l'accueil", async () => {
    const fetchMock = vi.fn().mockResolvedValue(
      new Response(JSON.stringify({ data: { ...user, must_change_password: false } }), { status: 200 }),
    );
    vi.stubGlobal("fetch", fetchMock);
    renderIn("fr");

    expect(await screen.findByText(/mot de passe actuel est provisoire/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Se déconnecter" })).toBeInTheDocument();
    fill("provisoire-2026", "nouveau-mot-2026");
    fireEvent.click(screen.getByRole("button", { name: "Changer le mot de passe" }));

    await waitFor(() => expect(replace).toHaveBeenCalledWith("/"));
    expect(fetchMock.mock.calls[0][0]).toMatch(/\/api\/v1\/auth\/password$/);
    expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({
      current_password: "provisoire-2026", password: "nouveau-mot-2026", password_confirmation: "nouveau-mot-2026",
    });
    expect(loadSession()?.user.must_change_password).toBe(false);
  });

  it("flags a mismatch and shows the API error in English", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn().mockResolvedValue(
        new Response(JSON.stringify({
          code: "REGLE_METIER", title: "Business rule",
          errors: [{ field: "current_password", code: "MOT_DE_PASSE_ACTUEL_INCORRECT", message: "The current password is incorrect." }],
        }), { status: 422 }),
      ),
    );
    renderIn("en");

    fill("wrong", "new-password-2026", "other-2026");
    expect(await screen.findByText("The two new passwords do not match.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Change password" })).toBeDisabled();

    fill("wrong", "new-password-2026");
    fireEvent.click(screen.getByRole("button", { name: "Change password" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("The current password is incorrect.");
    expect(replace).not.toHaveBeenCalled();
  });

  it("renvoie vers la connexion sans session", async () => {
    window.localStorage.clear();
    renderIn("fr");
    await waitFor(() => expect(replace).toHaveBeenCalledWith("/login"));
  });
});
