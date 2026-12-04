// Appels génériques de l'API SIGLS (/api/v1) pour les modules : la langue
// part dans Accept-Language, le jeton dans Authorization, et les POST qui
// créent une pièce portent une Idempotency-Key (un double clic ne crée
// qu'une seule pièce).

import { API_URL } from "./api";
import { headers, toApiError } from "./auth";
import { newKey } from "./stock";

export type Ctx = { token: string; locale: string };

export async function apiGet<T>(ctx: Ctx, path: string): Promise<T> {
  const res = await fetch(`${API_URL}/api/v1${path}`, { headers: headers(ctx.locale, ctx.token), cache: "no-store" });
  if (!res.ok) throw await toApiError(res);
  return (await res.json()) as T;
}

/** Envoie une écriture et renvoie le membre « data » de la réponse. */
export async function apiSend<T>(ctx: Ctx, method: "POST" | "PATCH" | "PUT" | "DELETE", path: string, body: unknown, idempotent = false): Promise<T> {
  const h = headers(ctx.locale, ctx.token);
  if (idempotent) h["Idempotency-Key"] = newKey();
  const res = await fetch(`${API_URL}/api/v1${path}`, { method, headers: h, body: method === "DELETE" ? undefined : JSON.stringify(body ?? {}) });
  if (!res.ok) throw await toApiError(res);
  return ((await res.json()) as { data: T }).data;
}
