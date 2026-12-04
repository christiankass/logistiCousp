// Outils communs des tests de modules : faux serveur d'API, rendu dans une
// langue, session enregistrée. Le mock de @/i18n/navigation reste dans
// chaque fichier de test (vi.mock est remonté en tête de fichier).
import { render } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import type { ReactNode } from "react";
import { vi } from "vitest";
import en from "../../messages/en.json";
import fr from "../../messages/fr.json";
import { formats } from "@/i18n/formats";
import { saveSession, type Profile } from "@/lib/auth";

export const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status });

export type Sent = { url: string; method: string; body: unknown; headers: Record<string, string> };

/** Faux fetch : les GET lisent routes[chemin], les écritures passent par onSend. */
export function api(user: Profile, routes: Record<string, unknown>, onSend?: (sent: Sent) => Response) {
  return vi.fn(async (url: string, init?: RequestInit) => {
    const u = new URL(url);
    const path = u.pathname.replace("/api/v1", "");
    if (init?.method && init.method !== "GET" && onSend) {
      return onSend({ url, method: init.method, body: init.body ? JSON.parse(String(init.body)) : null, headers: (init.headers ?? {}) as Record<string, string> });
    }
    if (path === "/me") return json({ data: user });
    const withQuery = `${path}${u.search}`;
    return json(routes[withQuery] ?? routes[path] ?? { data: [] });
  });
}

export function renderIn(locale: "fr" | "en", ui: ReactNode) {
  return render(
    <NextIntlClientProvider locale={locale} messages={locale === "fr" ? fr : en} formats={formats} timeZone="Africa/Kinshasa">
      {ui}
    </NextIntlClientProvider>,
  );
}

export function signIn(user: Profile) {
  window.localStorage.clear();
  saveSession({ token: "1|abc", expiresAt: new Date(Date.now() + 3600_000).toISOString(), user });
}

export function profile(capabilities: string[], modules: { code: string; name: string }[] = []): Profile {
  return {
    id: 1, full_name: "Didier", email: "agent@sigls.local", preferred_locale: "fr",
    organization: { id: 1, code: "INSP", name: "INSP" }, roles: [], modules, capabilities,
  };
}
