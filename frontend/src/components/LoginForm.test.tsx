import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import en from "../../messages/en.json";
import fr from "../../messages/fr.json";
import { formats } from "@/i18n/formats";
import { loadSession } from "@/lib/auth";
import { LoginForm } from "./LoginForm";

const replace = vi.fn();
vi.mock("@/i18n/navigation", () => ({ useRouter: () => ({ replace }) }));

function renderIn(locale: "fr" | "en") {
  return render(
    <NextIntlClientProvider locale={locale} messages={locale === "fr" ? fr : en} formats={formats} timeZone="Africa/Kinshasa">
      <LoginForm />
    </NextIntlClientProvider>,
  );
}

function fill(email: string, password: string) {
  fireEvent.change(screen.getByLabelText(/e-mail|email/i), { target: { value: email } });
  fireEvent.change(screen.getByLabelText(/mot de passe|password/i), { target: { value: password } });
}

const user = {
  id: 1, full_name: "Admin", email: "admin@sigls.local", preferred_locale: "fr",
  organization: { id: 1, code: "INSP", name: "INSP" }, roles: [], modules: [],
};

beforeEach(() => {
  window.localStorage.clear();
  replace.mockReset();
});
afterEach(() => vi.unstubAllGlobals());

describe("LoginForm", () => {
  it("connecte l'utilisateur et garde la session", async () => {
    const expires = new Date(Date.now() + 3600_000).toISOString();
    const fetchMock = vi.fn().mockResolvedValue(
      new Response(JSON.stringify({ token: "1|abc", token_type: "Bearer", expires_at: expires, user }), { status: 200 }),
    );
    vi.stubGlobal("fetch", fetchMock);
    renderIn("fr");

    fill("admin@sigls.local", "secret");
    fireEvent.click(screen.getByRole("button", { name: "Se connecter" }));

    await waitFor(() => expect(replace).toHaveBeenCalledWith("/"));
    expect(loadSession()?.token).toBe("1|abc");
    expect(fetchMock.mock.calls[0][0]).toMatch(/\/api\/v1\/auth\/login$/);
    expect(fetchMock.mock.calls[0][1].headers["Accept-Language"]).toBe("fr");
  });

  it("envoie vers le changement de mot de passe quand il est provisoire", async () => {
    const expires = new Date(Date.now() + 3600_000).toISOString();
    vi.stubGlobal(
      "fetch",
      vi.fn().mockResolvedValue(
        new Response(JSON.stringify({ token: "1|abc", expires_at: expires, user: { ...user, must_change_password: true } }), { status: 200 }),
      ),
    );
    renderIn("fr");

    fill("admin@sigls.local", "provisoire-2026");
    fireEvent.click(screen.getByRole("button", { name: "Se connecter" }));

    await waitFor(() => expect(replace).toHaveBeenCalledWith("/password"));
  });

  it("shows the translated API error in English", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn().mockResolvedValue(
        new Response(
          JSON.stringify({ code: "IDENTIFIANTS_INVALIDES", title: "Invalid credentials", detail: "The email address or password is incorrect." }),
          { status: 401 },
        ),
      ),
    );
    renderIn("en");

    fill("admin@sigls.local", "wrong");
    fireEvent.click(screen.getByRole("button", { name: "Sign in" }));

    expect(await screen.findByRole("alert")).toHaveTextContent("The email address or password is incorrect.");
    expect(replace).not.toHaveBeenCalled();
    expect(loadSession()).toBeNull();
  });

  it("explique quand le serveur est injoignable", async () => {
    vi.stubGlobal("fetch", vi.fn().mockRejectedValue(new TypeError("network")));
    renderIn("fr");

    fill("admin@sigls.local", "secret");
    fireEvent.click(screen.getByRole("button", { name: "Se connecter" }));

    expect(await screen.findByRole("alert")).toHaveTextContent("Le serveur est injoignable");
  });
});
