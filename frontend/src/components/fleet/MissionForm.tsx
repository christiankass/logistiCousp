"use client";

import { useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { fleetApi, type FleetOptions } from "@/lib/fleet";
import { Alerts, Button, ButtonGroup, Field, FormGrid, Input, PageTitle, Select } from "../ui";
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

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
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
      <PageTitle>{t("form.title")}</PageTitle>
      <p className="text-muted">{t("form.intro")}</p>
      <Alerts error={error} />
      {options && sites.length === 0 ? (
        <p className="text-muted">{t("form.noSite")}</p>
      ) : (
        <FormGrid
          card
          onSubmit={(e) => {
            e.preventDefault();
            void submit();
          }}
        >
          <Field>
            {t("form.site")}
            <Select required value={form.site || String(sites[0]?.id ?? "")} onChange={set("site")}>
              {sites.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.code} – {s.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("form.destination")}
            <Input required minLength={2} value={form.destination} onChange={set("destination")} />
          </Field>
          <Field className="col-span-full">
            {t("form.purpose")}
            <Input required minLength={3} value={form.purpose} onChange={set("purpose")} />
          </Field>
          <Field>
            {t("form.start")}
            <Input type="datetime-local" required value={form.start} onChange={set("start")} />
          </Field>
          <Field>
            {t("form.end")}
            <Input type="datetime-local" required value={form.end} onChange={set("end")} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending}>
              {t("form.submit")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
    </>
  );
}
