"use client";

import { useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { useRouter } from "@/i18n/navigation";
import { assetsApi, type AssetSummary } from "@/lib/assets";
import { ApiError } from "@/lib/auth";
import { fleetApi, type Vehicle } from "@/lib/fleet";
import { PRIORITIES, maintenanceApi, type Priority, type TargetKind, type TicketType } from "@/lib/maintenance";
import { Alerts, Button, ButtonGroup, Checkbox, CheckField, Field, Fieldset, FormGrid, Input, Legend, PageTitle, Select, Textarea } from "../ui";
import { hasCapability, useSession } from "../useSession";
import { MaintenanceNav } from "./MaintenanceNav";

type Choice = { id: number; code: string; label: string };

/**
 * Signalement d'une panne (ou demande d'entretien) sur un équipement ou un
 * véhicule. Ouvert depuis la fiche d'un bien, celui-ci est déjà choisi.
 */
export function TicketForm({ assetId, vehicleId }: { assetId?: number; vehicleId?: number }) {
  const t = useTranslations("Maintenance");
  const ctx = useSession();
  const router = useRouter();
  const [kind, setKind] = useState<TargetKind>(vehicleId ? "VEHICLE" : "ASSET");
  const [fixed, setFixed] = useState<Choice | null>(null);
  const [q, setQ] = useState("");
  const [assets, setAssets] = useState<AssetSummary[]>([]);
  const [vehicles, setVehicles] = useState<Vehicle[]>([]);
  const [target, setTarget] = useState("");
  const [type, setType] = useState<TicketType>("CORRECTIVE");
  const [priority, setPriority] = useState<Priority>("NORMALE");
  const [description, setDescription] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  // Bien imposé par la fiche d'origine.
  useEffect(() => {
    if (!ctx) return;
    const fail = (e: unknown) => setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    if (assetId) assetsApi.get(ctx, assetId).then((a) => setFixed({ id: a.id, code: a.inventory_number, label: a.designation })).catch(fail);
    else if (vehicleId) fleetApi.vehicle(ctx, vehicleId).then((v) => setFixed({ id: v.id, code: v.plate_number, label: [v.brand, v.model].filter(Boolean).join(" ") })).catch(fail);
  }, [ctx, assetId, vehicleId, t]);

  useEffect(() => {
    if (!ctx || fixed || assetId || vehicleId) return;
    const timer = setTimeout(() => {
      if (kind === "ASSET") assetsApi.list(ctx, { q: q.trim() }).then((r) => setAssets(r.data.filter((a) => a.status !== "REFORME"))).catch(() => setAssets([]));
      else fleetApi.vehicles(ctx, { q: q.trim() }).then((r) => setVehicles(r.data.filter((v) => v.status !== "REFORME"))).catch(() => setVehicles([]));
    }, q ? 300 : 0);
    return () => clearTimeout(timer);
  }, [ctx, kind, q, fixed, assetId, vehicleId]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;
  const manager = hasCapability(session.user, "maintenance.manage");
  const choices: Choice[] = kind === "ASSET"
    ? assets.map((a) => ({ id: a.id, code: a.inventory_number, label: a.designation }))
    : vehicles.map((v) => ({ id: v.id, code: v.plate_number, label: [v.brand, v.model].filter(Boolean).join(" ") }));
  const chosen = fixed?.id ?? (target ? Number(target) : choices.length === 1 ? choices[0].id : 0);

  async function submit() {
    setPending(true);
    setError(null);
    try {
      const created = await maintenanceApi.report(session, {
        ...(kind === "ASSET" ? { asset_id: chosen } : { vehicle_id: chosen }),
        ticket_type: type, priority, description: description.trim(),
      });
      router.push(`/maintenance/${created.id}`);
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
      setPending(false);
    }
  }

  return (
    <>
      <MaintenanceNav user={session.user} current="new" />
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
        {fixed ? (
          <p className="col-span-full">
            <strong>{fixed.code}</strong> · {fixed.label}
          </p>
        ) : (
          <>
            <Fieldset layout="checks">
              <Legend>{t("form.kind")}</Legend>
              {(["ASSET", "VEHICLE"] as const).map((k) => (
                <CheckField key={k}>
                  <Checkbox type="radio" name="kind" checked={kind === k} onChange={() => { setKind(k); setTarget(""); }} /> {t(`kind.${k}`)}
                </CheckField>
              ))}
            </Fieldset>
            <Field>
              {t("form.search")}
              <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t(`form.searchPlaceholder.${kind}`)} />
            </Field>
            <Field>
              {t(`kind.${kind}`)}
              <Select required value={target} onChange={(e) => setTarget(e.target.value)}>
                <option value="">{t("form.choose")}</option>
                {choices.map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.code} · {c.label}
                  </option>
                ))}
              </Select>
            </Field>
          </>
        )}
        {manager && (
          <Field>
            {t("form.type")}
            <Select value={type} onChange={(e) => setType(e.target.value as TicketType)}>
              <option value="CORRECTIVE">{t("type.CORRECTIVE")}</option>
              <option value="PREVENTIVE">{t("type.PREVENTIVE")}</option>
            </Select>
          </Field>
        )}
        <Field>
          {t("form.priority")}
          <Select value={priority} onChange={(e) => setPriority(e.target.value as Priority)}>
            {PRIORITIES.map((p) => (
              <option key={p} value={p}>
                {t(`priority.${p}`)}
              </option>
            ))}
          </Select>
        </Field>
        <Field className="col-span-full">
          {t("form.description")}
          <Textarea required minLength={3} maxLength={2000} rows={4} value={description} onChange={(e) => setDescription(e.target.value)} placeholder={t("form.descriptionPlaceholder")} />
        </Field>
        <p className="col-span-full text-sm text-muted">{type === "CORRECTIVE" ? t(`form.effect.${kind}`) : t("form.effect.PREVENTIVE")}</p>
        <ButtonGroup className="col-span-full">
          <Button type="submit" disabled={pending || !chosen}>
            {pending ? t("form.sending") : t("form.submit")}
          </Button>
        </ButtonGroup>
      </FormGrid>
    </>
  );
}
