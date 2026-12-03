"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useCallback, useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { assetsApi, type AssetSummary } from "@/lib/assets";
import { ApiError } from "@/lib/auth";
import { fleetApi, type Vehicle } from "@/lib/fleet";
import { maintenanceApi, type Plan, type TargetKind } from "@/lib/maintenance";
import { Alerts, Badge, toDate } from "../common/ui";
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

  if (!ctx) return <p className="muted">{t("loading")}</p>;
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
      <h1>{t("plans.title")}</h1>
      <p className="muted">{t("plans.intro")}</p>
      <Alerts notice={notice} error={error} />
      {manage && due > 0 && (
        <p>
          <button type="button" disabled={pending} onClick={() => void act(async () => t("plans.generated", { count: (await maintenanceApi.runPlans(session)).created }))}>
            {t("plans.run", { count: due })}
          </button>
        </p>
      )}
      {plans === null ? (
        <p className="muted">{t("loading")}</p>
      ) : plans.length === 0 ? (
        <p className="muted">{t("plans.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("plans.name")}</th>
                <th>{t("list.target")}</th>
                <th>{t("plans.interval")}</th>
                <th>{t("plans.last")}</th>
                <th>{t("plans.next")}</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {plans.map((p) => (
                <tr key={p.id} className={p.is_active ? undefined : "muted"}>
                  <td>
                    <strong>{p.name}</strong>
                    <div>
                      {p.due ? <Badge tone={dueTone[p.due]}>{t(`plans.due.${p.due}`)}</Badge> : <Badge>{t("plans.inactive")}</Badge>}
                    </div>
                  </td>
                  <td>
                    {p.target.code}
                    <div className="muted small">{p.target.label}</div>
                  </td>
                  <td>
                    {[p.interval_days && t("plans.everyDays", { days: p.interval_days }), p.interval_km && t("plans.everyKm", { km: format.number(p.interval_km) })]
                      .filter(Boolean)
                      .join(t("plans.or"))}
                  </td>
                  <td>
                    {p.last_done_at ? format.dateTime(toDate(p.last_done_at), "short") : "—"}
                    {p.last_done_km !== null && <div className="muted small">{format.number(p.last_done_km)} km</div>}
                  </td>
                  <td>
                    {p.next_due_at ? format.dateTime(toDate(p.next_due_at), "short") : ""}
                    {p.next_due_km !== null && (
                      <div className="small">
                        {t("plans.kmProgress", { next: format.number(p.next_due_km), current: format.number(p.current_km ?? 0) })}
                      </div>
                    )}
                  </td>
                  <td>
                    {p.open_ticket_id !== null && <Link href={`/maintenance/${p.open_ticket_id}`}>{t("plans.openTicket")}</Link>}
                    {p.can_manage && (
                      <button type="button" className="secondary small" disabled={pending}
                        onClick={() => void act(async () => {
                          await maintenanceApi.updatePlan(session, p.id, { is_active: !p.is_active });
                          return t(p.is_active ? "plans.deactivated" : "plans.activated", { name: p.name });
                        })}
                      >
                        {p.is_active ? t("plans.deactivate") : t("plans.activate")}
                      </button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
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
    <form
      className="card form-grid"
      onSubmit={(e) => {
        e.preventDefault();
        void onSave({
          ...(kind === "ASSET" ? { asset_id: Number(form.target) } : { vehicle_id: Number(form.target) }),
          name: form.name.trim(), interval_days: num(form.days), interval_km: kind === "VEHICLE" ? num(form.km) : null,
          last_done_at: form.lastAt || null, last_done_km: kind === "VEHICLE" ? num(form.lastKm) : null,
        }).then(() => setForm({ target: "", name: "", days: "", km: "", lastAt: "", lastKm: "" }));
      }}
    >
      <h2>{t("new")}</h2>
      <fieldset className="checks">
        {(["VEHICLE", "ASSET"] as const).map((k) => (
          <label key={k} className="checkbox">
            <input type="radio" name="plan-kind" checked={kind === k} onChange={() => { setKind(k); setForm((f) => ({ ...f, target: "" })); }} /> {tk(k)}
          </label>
        ))}
      </fieldset>
      <label>
        {tk(kind)}
        <select required value={form.target} onChange={set("target")}>
          <option value="">{t("choose")}</option>
          {kind === "ASSET"
            ? assets.map((a) => <option key={a.id} value={a.id}>{a.inventory_number} · {a.designation}</option>)
            : vehicles.map((v) => <option key={v.id} value={v.id}>{v.plate_number} · {[v.brand, v.model].filter(Boolean).join(" ")}</option>)}
        </select>
      </label>
      <label>
        {t("name")}
        <input required minLength={3} maxLength={200} value={form.name} onChange={set("name")} placeholder={t("namePlaceholder")} />
      </label>
      <label>
        {t("intervalDays")}
        <input type="number" min={1} value={form.days} onChange={set("days")} />
      </label>
      {kind === "VEHICLE" && (
        <label>
          {t("intervalKm")}
          <input type="number" min={1} value={form.km} onChange={set("km")} />
        </label>
      )}
      <label>
        {t("lastAt")}
        <input type="date" value={form.lastAt} onChange={set("lastAt")} />
      </label>
      {kind === "VEHICLE" && (
        <label>
          {t("lastKm")}
          <input type="number" min={0} value={form.lastKm} onChange={set("lastKm")} />
        </label>
      )}
      <p className="wide muted small">{t("hint")}</p>
      <div className="wide">
        <button type="submit" disabled={pending || (!form.days && !form.km)}>{t("submit")}</button>
      </div>
    </form>
  );
}
