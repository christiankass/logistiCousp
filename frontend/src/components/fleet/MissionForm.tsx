"use client";

import { useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { fleetApi, type FleetOptions } from "@/lib/fleet";
import { Alerts } from "../common/ui";
import { useSession } from "../useSession";
import { FleetNav } from "./FleetNav";

/** Demande de mission : site de départ, motif, destination et période. */
export function MissionForm() {
  const t = useTranslations("Fleet");
  const ctx = useSession();
  const router = useRouter();
  const [options, setOptions] = useState<FleetOptions | null>(null);
  const [form, setForm] = useState({ site: "", purpose: "", destination: "", start: "", end: "" });
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    fleetApi.options(ctx).then(setOptions).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;
  const sites = options?.sites.filter((s) => s.request) ?? [];
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }));

  async function submit() {
    setPending(true);
    setError(null);
    try {
      const created = await fleetApi.requestMission(session, {
        origin_site_id: Number(form.site || sites[0]?.id), purpose: form.purpose.trim(), destination: form.destination.trim(),
        planned_start: new Date(form.start).toISOString(), planned_end: new Date(form.end).toISOString(),
      });
      router.push(`/fleet/missions/${created.id}`);
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
      setPending(false);
    }
  }

  return (
    <>
      <FleetNav user={session.user} current="new" />
      <h1>{t("form.title")}</h1>
      <p className="muted">{t("form.intro")}</p>
      <Alerts error={error} />
      {options && sites.length === 0 ? (
        <p className="muted">{t("form.noSite")}</p>
      ) : (
        <form
          className="card form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void submit();
          }}
        >
          <label>
            {t("form.site")}
            <select required value={form.site || String(sites[0]?.id ?? "")} onChange={set("site")}>
              {sites.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.code} – {s.name}
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("form.destination")}
            <input required minLength={2} value={form.destination} onChange={set("destination")} />
          </label>
          <label className="wide">
            {t("form.purpose")}
            <input required minLength={3} value={form.purpose} onChange={set("purpose")} />
          </label>
          <label>
            {t("form.start")}
            <input type="datetime-local" required value={form.start} onChange={set("start")} />
          </label>
          <label>
            {t("form.end")}
            <input type="datetime-local" required value={form.end} onChange={set("end")} />
          </label>
          <div className="actions wide">
            <button type="submit" disabled={pending}>
              {t("form.submit")}
            </button>
          </div>
        </form>
      )}
    </>
  );
}
