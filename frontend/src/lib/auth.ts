// Session de l'utilisateur dans la PWA : connexion à l'API (/api/v1/auth/login),
// jeton Sanctum conservé dans le navigateur, profil (/api/v1/me) et déconnexion.

import { API_URL } from "./api";

export type ScopeType = "PLATEFORME" | "ORGANISATION" | "PROVINCE" | "SITE" | "ENTREPOT" | "DIRECTION";
export type Role = { code: string; name: string; scope_type: ScopeType; scope_id: number | null };
export type Profile = {
  id: number;
  full_name: string;
  email: string;
  preferred_locale: "fr" | "en";
  organization: { id: number; code: string; name: string } | null;
  roles: Role[];
  modules: { code: string; name: string }[];
  /** Capacités détenues sur au moins un périmètre (stock.read, stock.receive…). */
  capabilities?: string[];
  /** Mot de passe provisoire (1re connexion, réinitialisation) : à changer avant toute autre action. */
  must_change_password?: boolean;
};
export type Session = { token: string; expiresAt: string; user: Profile };

export type FieldError = { field?: string; code?: string; message?: string | null };

/** Erreur Problem Details renvoyée par l'API (titre et détail déjà traduits). */
export class ApiError extends Error {
  constructor(
    public readonly status: number,
    public readonly code: string,
    public readonly title: string,
    public readonly detail?: string,
    public readonly errors: FieldError[] = [],
  ) {
    super(detail ?? title);
  }

  /** Message le plus précis : les messages par champ, sinon le détail, sinon le titre. */
  get userMessage(): string {
    const messages = this.errors.map((e) => e.message).filter((m): m is string => !!m);
    return messages.length ? messages.join(" ") : (this.detail ?? this.title);
  }
}

const STORAGE_KEY = "sigls.session";

function storage(): Storage | null {
  try {
    return typeof window === "undefined" ? null : window.localStorage;
  } catch {
    return null;
  }
}

export function loadSession(now: Date = new Date()): Session | null {
  try {
    const raw = storage()?.getItem(STORAGE_KEY);
    if (!raw) return null;
    const session = JSON.parse(raw) as Session;
    if (!session.token || new Date(session.expiresAt) <= now) {
      clearSession();
      return null;
    }
    return session;
  } catch {
    return null;
  }
}

export function saveSession(session: Session): void {
  try {
    storage()?.setItem(STORAGE_KEY, JSON.stringify(session));
  } catch {
    // Stockage indisponible (navigation privée) : la session dure le temps de la page.
  }
}

export function clearSession(): void {
  try {
    storage()?.removeItem(STORAGE_KEY);
  } catch {
    // rien à faire
  }
}

export async function toApiError(res: Response): Promise<ApiError> {
  try {
    const body = (await res.json()) as { code?: string; title?: string; detail?: string; errors?: FieldError[] };
    return new ApiError(res.status, body.code ?? "ERREUR_INTERNE", body.title ?? res.statusText, body.detail, body.errors ?? []);
  } catch {
    return new ApiError(res.status, "ERREUR_INTERNE", res.statusText);
  }
}

export function headers(locale: string, token?: string): Record<string, string> {
  return {
    Accept: "application/json",
    "Accept-Language": locale,
    "Content-Type": "application/json",
    ...(token ? { Authorization: `Bearer ${token}` } : {}),
  };
}

export async function login(email: string, password: string, locale: string): Promise<Session> {
  const res = await fetch(`${API_URL}/api/v1/auth/login`, {
    method: "POST",
    headers: headers(locale),
    body: JSON.stringify({ email, password, device_name: "pwa" }),
  });
  if (!res.ok) throw await toApiError(res);
  const body = (await res.json()) as { token: string; expires_at: string; user: Profile };
  const session = { token: body.token, expiresAt: body.expires_at, user: body.user };
  saveSession(session);
  return session;
}

/** Page où envoyer l'utilisateur après la connexion ou au chargement d'un écran. */
export function homeFor(user: Profile): "/" | "/password" {
  return user.must_change_password ? "/password" : "/";
}

/**
 * Change le mot de passe de l'utilisateur connecté (POST /auth/password) et
 * met à jour le profil de la session : les autres jetons sont révoqués côté
 * API, celui-ci reste valable.
 */
export async function changePassword(
  session: Session,
  locale: string,
  input: { current_password: string; password: string; password_confirmation: string },
): Promise<Session> {
  const res = await fetch(`${API_URL}/api/v1/auth/password`, {
    method: "POST",
    headers: headers(locale, session.token),
    body: JSON.stringify(input),
  });
  if (!res.ok) throw await toApiError(res);
  const user = ((await res.json()) as { data: Profile }).data;
  const updated = { ...session, user };
  saveSession(updated);
  return updated;
}

export async function fetchMe(token: string, locale: string): Promise<Profile> {
  const res = await fetch(`${API_URL}/api/v1/me`, { headers: headers(locale, token), cache: "no-store" });
  if (!res.ok) throw await toApiError(res);
  return ((await res.json()) as { data: Profile }).data;
}

export async function logout(token: string, locale: string): Promise<void> {
  try {
    await fetch(`${API_URL}/api/v1/auth/logout`, { method: "POST", headers: headers(locale, token) });
  } finally {
    clearSession();
  }
}
