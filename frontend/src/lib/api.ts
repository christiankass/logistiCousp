// Client minimal de l'API SIGLS (/api/v1). La langue choisie est toujours
// transmise par Accept-Language pour que les erreurs reviennent traduites.

export const API_URL = (process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000").replace(/\/$/, "");

export type HealthResponse = {
  status: "ok" | "fail";
  checks: Record<string, "ok" | "fail">;
  version?: string;
  time?: string;
};

export async function fetchHealth(locale: string, signal?: AbortSignal): Promise<HealthResponse> {
  const res = await fetch(`${API_URL}/health`, {
    headers: { Accept: "application/json", "Accept-Language": locale },
    cache: "no-store",
    signal,
  });
  const body = (await res.json()) as HealthResponse;
  if (!res.ok) return { ...body, status: "fail" };
  return body;
}
