"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { emergencyApi, type Report } from "@/lib/emergency";
import { Alerts, Fact } from "../common/ui";
import { useSession } from "../useSession";
import { EmergencyNav, OperationBadge } from "./EmergencyNav";

/** Bilan de fin d'intervention, imprimable (RG-51). */
export function OperationReport({ id }: { id: number }) {
  const t = useTranslations("Emergency");
  const format = useFormatter();
  const ctx = useSession();
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    emergencyApi.report(ctx, id).then(setReport).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, id, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  if (report === null) {
    return (
      <>
        <EmergencyNav user={ctx.user} current={null} />
        {error ? <Alerts error={error} /> : <p className="muted">{t("loading")}</p>}
      </>
    );
  }
  const r = report;
  const o = r.operation;
  const qty = (v: number) => format.number(v, "quantity");

  return (
    <>
      <div className="no-print">
        <EmergencyNav user={ctx.user} current={null} />
        <p className="actions">
          <Link href={`/emergencies/${id}`}>← {t("report.back")}</Link>
          <button type="button" className="secondary small" onClick={() => window.print()}>{t("report.print")}</button>
        </p>
      </div>
      <h1>
        {t("report.title", { code: o.code })} <OperationBadge status={o.status} />
      </h1>
      <p className="muted">{o.name}</p>
      <div className="card">
        <dl className="facts">
          <Fact label={t("detail.hazard")}>{t(`hazard.${o.hazard}`)}</Fact>
          <Fact label={t("detail.province")}>{o.province.name}</Fact>
          <Fact label={t("detail.coordinator")}>{o.coordinator.full_name}</Fact>
          <Fact label={t("report.period")}>
            {o.ended_at
              ? format.dateTimeRange(new Date(o.started_at), new Date(o.ended_at), "short")
              : t("team.since", { from: format.dateTime(new Date(o.started_at), "short") })}
          </Fact>
          <Fact label={t("report.generated")}>{format.dateTime(new Date(r.generated_at), "withTime")}</Fact>
        </dl>
      </div>
      <div className="grid kpis">
        <section className="card">
          <p className="muted small">{t("report.requests")}</p>
          <p className="kpi">{format.number(r.requests.count)}</p>
        </section>
        <section className="card">
          <p className="muted small">{t("report.stockValue")}</p>
          <p className="kpi">{format.number(r.stock_value_shipped, "usd")}</p>
        </section>
        <section className="card">
          <p className="muted small">{t("report.missions")}</p>
          <p className="kpi">{format.number(r.missions.count)}</p>
          <p className="small">{t("report.distance", { km: format.number(r.missions.distance_km) })}</p>
        </section>
        <section className="card">
          <p className="muted small">{t("report.team")}</p>
          <p className="kpi">{format.number(r.team.people)}</p>
          <p className="small">{t("report.personDays", { days: r.team.person_days })}</p>
        </section>
      </div>
      <h2>{t("report.needs")}</h2>
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th>{t("needs.product")}</th>
              <th className="num">{t("needs.needed")}</th>
              <th className="num">{t("needs.requested")}</th>
              <th className="num">{t("needs.approved")}</th>
              <th className="num">{t("needs.shipped")}</th>
              <th className="num">{t("needs.coverage")}</th>
            </tr>
          </thead>
          <tbody>
            {r.needs.map((n) => (
              <tr key={n.id}>
                <td>
                  {n.product.code} · {n.product.name}
                </td>
                <td className="num">{qty(n.qty_needed)} {n.product.unit_code}</td>
                <td className="num">{qty(n.qty_requested)}</td>
                <td className="num">{qty(n.qty_approved)}</td>
                <td className="num">{qty(n.qty_shipped)}</td>
                <td className="num">{n.coverage === null ? "—" : format.number(n.coverage, { style: "percent" })}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <div className="grid">
        <section className="card">
          <h2>{t("report.fuel")}</h2>
          {r.missions.fuel.length === 0 ? (
            <p className="muted">{t("resources.none")}</p>
          ) : (
            <ul className="history">
              {r.missions.fuel.map((f) => (
                <li key={f.currency}>
                  {t("report.fuelLine", { liters: format.number(f.liters), cost: format.number(f.cost, { style: "currency", currency: f.currency }) })}
                </li>
              ))}
            </ul>
          )}
        </section>
        <section className="card">
          <h2>{t("report.shipments")}</h2>
          {Object.keys(r.shipments).length === 0 ? (
            <p className="muted">{t("resources.none")}</p>
          ) : (
            <ul className="history">
              {Object.entries(r.shipments).map(([status, n]) => (
                <li key={status}>
                  {t(`shipmentStatus.${status as "LIVREE"}`)} : {n}
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>
      {o.closing_notes && (
        <>
          <h2>{t("detail.closingNotes")}</h2>
          <p className="card">{o.closing_notes}</p>
        </>
      )}
    </>
  );
}
