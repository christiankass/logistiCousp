"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useCallback, useEffect, useState } from "react";
import { assetsApi, type AssetSummary } from "@/lib/assets";
import { ApiError } from "@/lib/auth";
import { fleetApi, type Vehicle } from "@/lib/fleet";
import { maintenanceApi, type Plan, type TargetKind } from "@/lib/maintenance";
import { toDate } from "@/lib/date";
import {
  Alerts,
  Badge,
  Button,
  ButtonGroup,
  Checkbox,
  CheckField,
  Field,
  Fieldset,
  FormGrid,
  Input,
  PageTitle,
  SectionTitle,
  Select,
  Table,
  Td,
  TextLink,
  Th,
  Tr,
} from "../ui";
import { useSession, type SessionContext } from "../useSession";
import { MaintenanceNav } from "./MaintenanceNav";

const dueTone = { OVERDUE: "danger", SOON: "warn", OK: "ok" } as const;

/** Plans de maintenance préventive : échéances par date ou kilométrage. */
export function PlanList() {
  const t = useTranslations("Maintenance");
  const format = useFormatter();
  const ctx = useSession();
  const [plans, setPlans] = useState<Plan[] | null>(null);
  const [manage, setManage] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  const load = useCallback(() => {
    if (!ctx) return;
    maintenanceApi
      .plans(ctx)
      .then((r) => {
        setPlans(r.data);
        setManage(r.can.manage);
      })
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, t]);
  useEffect(load, [load]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;

  async function act(action: () => Promise<string>) {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      setNotice(await action());
      load();
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    } finally {
      setPending(false);
    }
  }

  const due = plans?.filter((p) => p.due === "OVERDUE" && p.open_ticket_id === null && p.can_manage).length ?? 0;

  return (
    <>
      <MaintenanceNav user={session.user} current="plans" />
      <PageTitle>{t("plans.title")}</PageTitle>
      <p className="text-muted">{t("plans.intro")}</p>
      <Alerts notice={notice} error={error} />
      {manage && due > 0 && (
        <p>
          <Button type="button" disabled={pending} onClick={() => void act(async () => t("plans.generated", { count: (await maintenanceApi.runPlans(session)).created }))}>
            {t("plans.run", { count: due })}
          </Button>
        </p>
      )}
      {plans === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : plans.length === 0 ? (
        <p className="text-muted">{t("plans.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("plans.name")}</Th>
              <Th>{t("list.target")}</Th>
              <Th>{t("plans.interval")}</Th>
              <Th>{t("plans.last")}</Th>
              <Th>{t("plans.next")}</Th>
              <Th />
            </Tr>
          </thead>
          <tbody>
            {plans.map((p) => (
              <Tr key={p.id} dimmed={!p.is_active}>
                <Td>
                  <strong>{p.name}</strong>
                  <div>
                    {p.due ? <Badge tone={dueTone[p.due]}>{t(`plans.due.${p.due}`)}</Badge> : <Badge>{t("plans.inactive")}</Badge>}
                  </div>
                </Td>
                <Td>
                  {p.target.code}
                  <div className="text-xs text-muted">{p.target.label}</div>
                </Td>
                <Td>
                  {[p.interval_days && t("plans.everyDays", { days: p.interval_days }), p.interval_km && t("plans.everyKm", { km: format.number(p.interval_km) })]
                    .filter(Boolean)
                    .join(t("plans.or"))}
                </Td>
                <Td>
                  {p.last_done_at ? format.dateTime(toDate(p.last_done_at), "short") : "—"}
                  {p.last_done_km !== null && <div className="text-xs text-muted">{format.number(p.last_done_km)} km</div>}
                </Td>
                <Td>
                  {p.next_due_at ? format.dateTime(toDate(p.next_due_at), "short") : ""}
                  {p.next_due_km !== null && (
                    <div className="text-xs">
                      {t("plans.kmProgress", { next: format.number(p.next_due_km), current: format.number(p.current_km ?? 0) })}
                    </div>
                  )}
                </Td>
                <Td>
                  {p.open_ticket_id !== null && <TextLink href={`/maintenance/${p.open_ticket_id}`}>{t("plans.openTicket")}</TextLink>}
                  {p.can_manage && (
                    <Button type="button" variant="secondary" size="sm" disabled={pending}
                      onClick={() => void act(async () => {
                        await maintenanceApi.updatePlan(session, p.id, { is_active: !p.is_active });
                        return t(p.is_active ? "plans.deactivated" : "plans.activated", { name: p.name });
                      })}
                    >
                      {p.is_active ? t("plans.deactivate") : t("plans.activate")}
                    </Button>
                  )}
                </Td>
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
      {manage && <PlanForm ctx={session} pending={pending} onSave={(body) => act(async () => {
        await maintenanceApi.createPlan(session, body);
        return t("plans.created", { name: body.name });
      })} />}
    </>
  );
}

function PlanForm({ ctx, pending, onSave }: { ctx: SessionContext; pending: boolean; onSave: (body: Parameters<typeof maintenanceApi.createPlan>[1]) => Promise<void> }) {
  const t = useTranslations("Maintenance.plans");
  const tk = useTranslations("Maintenance.kind");
  const [kind, setKind] = useState<TargetKind>("VEHICLE");
  const [assets, setAssets] = useState<AssetSummary[]>([]);
  const [vehicles, setVehicles] = useState<Vehicle[]>([]);
  const [form, setForm] = useState({ target: "", name: "", days: "", km: "", lastAt: "", lastKm: "" });

  useEffect(() => {
    assetsApi.list(ctx, {}).then((r) => setAssets(r.data.filter((a) => a.status !== "REFORME"))).catch(() => setAssets([]));
    fleetApi.vehicles(ctx).then((r) => setVehicles(r.data.filter((v) => v.status !== "REFORME"))).catch(() => setVehicles([]));
  }, [ctx]);
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }));
  const num = (v: string) => (v.trim() ? Number(v) : null);

  return (
    <FormGrid
      card
      onSubmit={(e) => {
        e.preventDefault();
        void onSave({
          ...(kind === "ASSET" ? { asset_id: Number(form.target) } : { vehicle_id: Number(form.target) }),
          name: form.name.trim(), interval_days: num(form.days), interval_km: kind === "VEHICLE" ? num(form.km) : null,
          last_done_at: form.lastAt || null, last_done_km: kind === "VEHICLE" ? num(form.lastKm) : null,
        }).then(() => setForm({ target: "", name: "", days: "", km: "", lastAt: "", lastKm: "" }));
      }}
    >
      <SectionTitle>{t("new")}</SectionTitle>
      <Fieldset layout="checks">
        {(["VEHICLE", "ASSET"] as const).map((k) => (
          <CheckField key={k}>
            <Checkbox type="radio" name="plan-kind" checked={kind === k} onChange={() => { setKind(k); setForm((f) => ({ ...f, target: "" })); }} /> {tk(k)}
          </CheckField>
        ))}
      </Fieldset>
      <Field>
        {tk(kind)}
        <Select required value={form.target} onChange={set("target")}>
          <option value="">{t("choose")}</option>
          {kind === "ASSET"
            ? assets.map((a) => <option key={a.id} value={a.id}>{a.inventory_number} · {a.designation}</option>)
            : vehicles.map((v) => <option key={v.id} value={v.id}>{v.plate_number} · {[v.brand, v.model].filter(Boolean).join(" ")}</option>)}
        </Select>
      </Field>
      <Field>
        {t("name")}
        <Input required minLength={3} maxLength={200} value={form.name} onChange={set("name")} placeholder={t("namePlaceholder")} />
      </Field>
      <Field>
        {t("intervalDays")}
        <Input type="number" min={1} value={form.days} onChange={set("days")} />
      </Field>
      {kind === "VEHICLE" && (
        <Field>
          {t("intervalKm")}
          <Input type="number" min={1} value={form.km} onChange={set("km")} />
        </Field>
      )}
      <Field>
        {t("lastAt")}
        <Input type="date" value={form.lastAt} onChange={set("lastAt")} />
      </Field>
      {kind === "VEHICLE" && (
        <Field>
          {t("lastKm")}
          <Input type="number" min={0} value={form.lastKm} onChange={set("lastKm")} />
        </Field>
      )}
      <p className="col-span-full text-sm text-muted">{t("hint")}</p>
      <ButtonGroup className="col-span-full">
        <Button type="submit" disabled={pending || (!form.days && !form.km)}>{t("submit")}</Button>
      </ButtonGroup>
    </FormGrid>
  );
}
