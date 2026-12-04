"use client";

import { useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { emergencyApi, type EmergencyOptions, type Hazard, type OperationStatus } from "@/lib/emergency";
import { Alerts } from "../common/ui";
import { useSession } from "../useSession";
import { EmergencyNav } from "./EmergencyNav";

/** Ouverture d'une opération d'urgence par le coordonnateur. */
export function OperationForm() {
  const t = useTranslations("Emergency");
  const ctx = useSession();
  const router = useRouter();
  const [options, setOptions] = useState<EmergencyOptions | null>(null);
  const [form, setForm] = useState({ org: "", name: "", hazard: "", province: "", zone: "", status: "ACTIVE" });
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    emergencyApi.options(ctx).then(setOptions).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }));

  async function submit() {
    setPending(true);
    setError(null);
    try {
      const created = await emergencyApi.open(session, {
        organization_id: form.org ? Number(form.org) : undefined, name: form.name.trim(), hazard: form.hazard as Hazard,
        province_id: Number(form.province), zone_description: form.zone.trim() || undefined, status: form.status as OperationStatus,
      });
      router.push(`/emergencies/${created.id}`);
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
      setPending(false);
    }
  }

  return (
    <>
      <EmergencyNav user={session.user} current="new" />
      <h1>{t("form.title")}</h1>
      <p className="muted">{t("form.intro")}</p>
      <Alerts error={error} />
      <form
        className="card form-grid"
        onSubmit={(e) => {
          e.preventDefault();
          void submit();
        }}
      >
        {options && options.organizations.length > 1 && (
          <label>
            {t("form.organization")}
            <select required value={form.org} onChange={set("org")}>
              <option value="">{t("form.choose")}</option>
              {options.organizations.map((o) => (
                <option key={o.id} value={o.id}>
                  {o.code}
                </option>
              ))}
            </select>
          </label>
        )}
        <label className="wide">
          {t("form.name")}
          <input required minLength={3} maxLength={200} value={form.name} onChange={set("name")} placeholder={t("form.namePlaceholder")} />
        </label>
        <label>
          {t("form.hazard")}
          <select required value={form.hazard} onChange={set("hazard")}>
            <option value="">{t("form.choose")}</option>
            {options?.hazards.map((h) => (
              <option key={h} value={h}>
                {t(`hazard.${h}`)}
              </option>
            ))}
          </select>
        </label>
        <label>
          {t("form.province")}
          <select required value={form.province} onChange={set("province")}>
            <option value="">{t("form.choose")}</option>
            {options?.provinces.map((p) => (
              <option key={p.id} value={p.id}>
                {p.name}
              </option>
            ))}
          </select>
        </label>
        <label>
          {t("form.phase")}
          <select value={form.status} onChange={set("status")}>
            <option value="ACTIVE">{t("status.ACTIVE")}</option>
            <option value="PREPARATION">{t("status.PREPARATION")}</option>
          </select>
        </label>
        <label className="wide">
          {t("form.zone")}
          <textarea rows={3} maxLength={2000} value={form.zone} onChange={set("zone")} placeholder={t("form.zonePlaceholder")} />
        </label>
        <p className="wide muted small">{t("form.effect")}</p>
        <div className="wide">
          <button type="submit" disabled={pending}>
            {pending ? t("form.sending") : t("form.submit")}
          </button>
        </div>
      </form>
    </>
  );
}
