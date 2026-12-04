"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { ApiError } from "@/lib/auth";
import { biApi, REPORTS, tone, type DashboardOptions, type Filters, type Indicator, type ReportCode, type Summary } from "@/lib/bi";
import { Alerts, Badge, toDate } from "../common/ui";
import { useSession } from "../useSession";

const FILTER_KEYS = ["organization_id", "province_id", "site_id", "warehouse_id", "department_id", "category_id"] as const;

/** Tableau de bord des indicateurs (§5.7), filtres et exports CSV / Excel. */
export function ReportsDashboard() {
  const t = useTranslations("Reports");
  const format = useFormatter();
  const ctx = useSession();
  const [options, setOptions] = useState<DashboardOptions | null>(null);
  const [draft, setDraft] = useState<Filters>({});
  const [filters, setFilters] = useState<Filters>({});
  const [summary, setSummary] = useState<Summary | null>(null);
  const [canExport, setCanExport] = useState(false);
  const [stockDate, setStockDate] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState<string | null>(null);

  const fail = (e: unknown) => setError(e instanceof ApiError ? e.userMessage : t("networkError"));

  useEffect(() => {
    if (!ctx) return;
    biApi.options(ctx).then(setOptions).catch(fail);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ctx]);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    biApi.summary(ctx, filters).then((r) => {
      setSummary(r.data);
      setCanExport(r.can.export);
      setDraft((d) => ({ ...d, from: d.from || r.data.period.from, to: d.to || r.data.period.to }));
    }).catch(fail);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ctx, filters]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  const set = (key: keyof Filters) => (e: { target: { value: string } }) => setDraft((d) => ({ ...d, [key]: e.target.value }));
  const apply = (e: FormEvent) => {
    e.preventDefault();
    setFilters({ ...draft });
  };
  const exportFile = async (code: ReportCode, fmt: "csv" | "xlsx") => {
    setBusy(`${code}-${fmt}`);
    setError(null);
    setNotice(null);
    try {
      const name = await biApi.download(session, code, fmt, filters, code === "stock-at-date" ? stockDate || undefined : undefined);
      setNotice(t("exports.done", { name }));
    } catch (e) {
      fail(e);
    } finally {
      setBusy(null);
    }
  };

  const value = (i: Indicator) => {
    if (i.value === null) return t("notAvailable");
    if (i.kind === "rate") return format.number(i.value, { style: "percent", maximumFractionDigits: 1 });
    if (i.kind === "money") return format.number(i.value, "usd");
    return t("days", { n: i.value });
  };
  const target = (i: Indicator) => {
    if (i.target === null) return null;
    const v = i.kind === "rate" ? format.number(i.target, { style: "percent", maximumFractionDigits: 1 }) : t("days", { n: i.target });
    return t(i.better === "higher" ? "targetAtLeast" : "targetAtMost", { value: v });
  };
  const detail = (i: Indicator) => {
    switch (i.code) {
      case "stock_availability": return t("detail.available", { n: i.numerator, total: i.denominator ?? 0 });
      case "stockout": return t("detail.out", { n: i.numerator, total: i.denominator ?? 0 });
      case "expiring_value": return t("detail.lots", { n: i.numerator });
      case "request_satisfaction": return t("detail.closed", { n: i.numerator });
      case "processing_time": return t("detail.delivered", { n: i.numerator });
      case "fefo_compliance": return t("detail.fefo", { n: i.numerator, total: i.denominator ?? 0 });
      case "fleet_availability": return t("detail.vehicles", { n: i.numerator, total: i.denominator ?? 0 });
      case "maintenance_rate": return t("detail.assets", { n: i.numerator, total: i.denominator ?? 0 });
    }
  };
  const pct = (v: number | null) => (v === null ? "—" : format.number(v, { style: "percent", maximumFractionDigits: 1 }));
  const day = (v: string) => format.dateTime(toDate(v), "short");
  const org = draft.organization_id ? Number(draft.organization_id) : null;
  const sites = options?.sites.filter((s) => (org === null || s.organization_id === org) && (!draft.province_id || s.province_id === Number(draft.province_id))) ?? [];
  const warehouses = options?.warehouses.filter((w) => (org === null || w.organization_id === org) && (!draft.site_id || w.site_id === Number(draft.site_id))) ?? [];
  const lists = {
    organization_id: options?.organizations ?? [],
    province_id: options?.provinces ?? [],
    site_id: sites,
    warehouse_id: warehouses,
    department_id: options?.departments.filter((d) => org === null || d.organization_id === org) ?? [],
    category_id: options?.categories ?? [],
  };

  return (
    <>
      <h1>{t("title")}</h1>
      <p className="muted">{t("intro")}</p>

      <form className="card form-grid" onSubmit={apply} aria-label={t("filters")}>
        <label>
          {t("from")}
          <input type="date" value={draft.from ?? ""} onChange={set("from")} />
        </label>
        <label>
          {t("to")}
          <input type="date" value={draft.to ?? ""} onChange={set("to")} />
        </label>
        {FILTER_KEYS.filter((k) => k !== "organization_id" || lists.organization_id.length > 1).map((k) => (
          <label key={k}>
            {t(`filter.${k}`)}
            <select value={draft[k] ?? ""} onChange={set(k)}>
              <option value="">{t("all")}</option>
              {lists[k].map((o) => (
                <option key={o.id} value={o.id}>
                  {k === "category_id" || k === "province_id" ? o.name : `${o.code} – ${o.name}`}
                </option>
              ))}
            </select>
          </label>
        ))}
        <div className="wide">
          <button type="submit">{t("apply")}</button>{" "}
          <button type="button" className="secondary" onClick={() => { setDraft({}); setFilters({}); }}>
            {t("reset")}
          </button>
        </div>
      </form>

      <Alerts notice={notice} error={error} />
      {summary === null ? (
        !error && <p className="muted">{t("loading")}</p>
      ) : (
        <>
          <p className="muted">{t("periodNote", { from: day(summary.period.from), to: day(summary.period.to) })}</p>
          <div className="grid kpis">
            {summary.indicators.map((i) => (
              <section key={i.code} className="card" aria-label={t(`indicator.${i.code}`)}>
                <p className="small muted">{t(`indicator.${i.code}`)}</p>
                <p className={i.value === null ? "kpi muted kpi-empty" : "kpi"}>{value(i)}</p>
                {tone(i) && (
                  <p>
                    <Badge tone={tone(i)}>{t(`tone.${tone(i)!}`)}</Badge>
                  </p>
                )}
                <p className="small">{detail(i)}</p>
                {target(i) && <p className="small muted">{target(i)}</p>}
                <p className="small muted">{t(i.snapshot ? "snapshot" : "period")}</p>
              </section>
            ))}
          </div>

          <div className="grid">
            <section className="card">
              <h2>{t("costs.title")}</h2>
              {summary.costs.length === 0 ? (
                <p className="muted">{t("costs.empty")}</p>
              ) : (
                <table>
                  <tbody>
                    {summary.costs.map((c) => (
                      <tr key={`${c.component}-${c.currency}`}>
                        <th scope="row">{t(`costs.${c.component}`)}</th>
                        <td className="num">{format.number(c.amount, { style: "currency", currency: c.currency })}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
              <p className="small muted">{t("costs.note")}</p>
            </section>
            <section className="card">
              <h2>{t("consumption.title")}</h2>
              {summary.consumption.length === 0 ? (
                <p className="muted">{t("consumption.empty")}</p>
              ) : (
                <table>
                  <thead>
                    <tr>
                      <th>{t("consumption.type")}</th>
                      <th className="num">{t("consumption.vehicles")}</th>
                      <th className="num">{t("consumption.rate")}</th>
                    </tr>
                  </thead>
                  <tbody>
                    {summary.consumption.map((c) => (
                      <tr key={c.vehicle_type}>
                        <td>{t(`vehicleType.${c.vehicle_type}`)}</td>
                        <td className="num">{c.vehicles}</td>
                        <td className="num">{c.l_per_100km === null ? "—" : format.number(c.l_per_100km, { maximumFractionDigits: 1 })}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
            </section>
          </div>

          <h2>{t("warehouses.title")}</h2>
          {summary.warehouses.length === 0 ? (
            <p className="muted">{t("warehouses.empty")}</p>
          ) : (
            <div className="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>{t("warehouses.warehouse")}</th>
                    <th className="num">{t("warehouses.references")}</th>
                    <th className="num">{t("warehouses.out")}</th>
                    <th className="num">{t("warehouses.availability")}</th>
                    <th className="num">{t("warehouses.value")}</th>
                    <th className="num">{t("warehouses.expiring")}</th>
                  </tr>
                </thead>
                <tbody>
                  {summary.warehouses.map((w) => (
                    <tr key={w.id}>
                      <td>
                        {w.organization_code} · {w.code}
                        <div className="small muted">{w.name}</div>
                      </td>
                      <td className="num">{w.references}</td>
                      <td className="num">{w.out}</td>
                      <td className="num">{pct(w.availability)}</td>
                      <td className="num">{format.number(w.stock_value, "usd")}</td>
                      <td className="num">{format.number(w.expiring_value, "usd")}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}

          {canExport && (
            <section className="card exports">
              <h2>{t("exports.title")}</h2>
              <p className="small muted">{t("exports.intro")}</p>
              {REPORTS.map((code) => (
                <div key={code} className="export-row">
                  <span>
                    <strong>{t(`exports.report.${code}`)}</strong>
                    <div className="small muted">{t(`exports.hint.${code}`)}</div>
                  </span>
                  {code === "stock-at-date" ? (
                    <label>
                      {t("exports.date")}
                      <input type="date" value={stockDate} onChange={(e) => setStockDate(e.target.value)} />
                    </label>
                  ) : (
                    <span />
                  )}
                  <span className="actions">
                    {(["csv", "xlsx"] as const).map((fmt) => (
                      <button key={fmt} type="button" className="secondary" disabled={busy !== null} onClick={() => exportFile(code, fmt)}
                        aria-label={t("exports.download", { report: t(`exports.report.${code}`), format: t(`exports.format.${fmt}`) })}>
                        {busy === `${code}-${fmt}` ? t("exports.preparing") : t(`exports.format.${fmt}`)}
                      </button>
                    ))}
                  </span>
                </div>
              ))}
            </section>
          )}
        </>
      )}
    </>
  );
}
