"use client";

import { useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { emergencyApi, type EmergencyOptions, type Hazard, type OperationStatus } from "@/lib/emergency";
import { Alerts, Button, ButtonGroup, Field, FormGrid, Input, PageTitle, Select, Textarea } from "../ui";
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

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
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
      <PageTitle>{t("form.title")}</PageTitle>
      <p className="text-muted">{t("form.intro")}</p>
      <Alerts error={error} />
      <FormGrid
        card
        onSubmit={(e) => {
          e.preventDefault();
          void submit();
        }}
      >
        {options && options.organizations.length > 1 && (
          <Field>
            {t("form.organization")}
            <Select required value={form.org} onChange={set("org")}>
              <option value="">{t("form.choose")}</option>
              {options.organizations.map((o) => (
                <option key={o.id} value={o.id}>
                  {o.code}
                </option>
              ))}
            </Select>
          </Field>
        )}
        <Field className="col-span-full">
          {t("form.name")}
          <Input required minLength={3} maxLength={200} value={form.name} onChange={set("name")} placeholder={t("form.namePlaceholder")} />
        </Field>
        <Field>
          {t("form.hazard")}
          <Select required value={form.hazard} onChange={set("hazard")}>
            <option value="">{t("form.choose")}</option>
            {options?.hazards.map((h) => (
              <option key={h} value={h}>
                {t(`hazard.${h}`)}
              </option>
            ))}
          </Select>
        </Field>
        <Field>
          {t("form.province")}
          <Select required value={form.province} onChange={set("province")}>
            <option value="">{t("form.choose")}</option>
            {options?.provinces.map((p) => (
              <option key={p.id} value={p.id}>
                {p.name}
              </option>
            ))}
          </Select>
        </Field>
        <Field>
          {t("form.phase")}
          <Select value={form.status} onChange={set("status")}>
            <option value="ACTIVE">{t("status.ACTIVE")}</option>
            <option value="PREPARATION">{t("status.PREPARATION")}</option>
          </Select>
        </Field>
        <Field className="col-span-full">
          {t("form.zone")}
          <Textarea rows={3} maxLength={2000} value={form.zone} onChange={set("zone")} placeholder={t("form.zonePlaceholder")} />
        </Field>
        <p className="col-span-full text-sm text-muted">{t("form.effect")}</p>
        <ButtonGroup className="col-span-full">
          <Button type="submit" disabled={pending}>
            {pending ? t("form.sending") : t("form.submit")}
          </Button>
        </ButtonGroup>
      </FormGrid>
    </>
  );
}
