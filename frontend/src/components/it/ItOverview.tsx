"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { itApi, type ItOverview as Overview } from "@/lib/it";
import { Alerts, Badge, toDate } from "../common/ui";
import { hasCapability, useSession } from "../useSession";
import { ExpiryBadge, ItNav } from "./ItNav";

const renewalHref = { license: "/it/licenses", contract: "/it/contracts", warranty: "/it/equipment" } as const;

/** Vue d'ensemble du parc : chiffres clés, renouvellements à prévoir, pannes en cours, répartition par type. */
export function ItOverview() {
  const t = useTranslations("It");
  const tm = useTranslations("Maintenance");
  const format = useFormatter();
  const ctx = useSession();
  const [data, setData] = useState<Overview | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    itApi.overview(ctx).then(setData).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;
  const date = (v: string) => format.dateTime(toDate(v), "short");
  const down = (data?.equipment.by_status.EN_PANNE ?? 0) + (data?.equipment.by_status.EN_REPARATION ?? 0);

  return (
    <>
      <ItNav user={session.user} current="overview" />
      <header className="page-head">
        <h1>{t("overview.title")}</h1>
        <p className="muted">{t("overview.intro")}</p>
      </header>
      <Alerts error={error} />
      {data === null ? (
        !error && <p className="muted">{t("loading")}</p>
      ) : (
        <div className="stack">
          <div className="grid kpis">
            <Kpi label={t("overview.kpi.equipment")} value={data.equipment.total} href="/it/equipment"
              hint={t("overview.kpi.assigned", { n: data.equipment.by_status.AFFECTE ?? 0 })} />
            <Kpi label={t("overview.kpi.workstations")} value={data.equipment.workstations} href="/it/equipment?view=workstations" />
            <Kpi label={t("overview.kpi.infrastructure")} value={data.equipment.infrastructure} href="/it/equipment?view=infrastructure" />
            <Kpi label={t("overview.kpi.down")} value={down} href="/it/equipment?view=down" tone={down > 0 ? "danger" : undefined}
              hint={t("overview.kpi.openTickets", { n: data.open_tickets })} />
            <Kpi label={t("overview.kpi.seats")} value={`${data.licenses.seats_used} / ${data.licenses.seats}`} href="/it/licenses"
              hint={t("overview.kpi.licenses", { n: data.licenses.active })} />
            <Kpi label={t("overview.kpi.contracts")} value={data.contracts_active} href="/it/contracts" />
          </div>

          <section className="card">
            <div className="section-head">
              <h2 className="section-title">{t("overview.renewals", { days: data.alert_days })}</h2>
            </div>
            {data.renewals.length === 0 ? (
              <p className="muted">{t("overview.noRenewal")}</p>
            ) : (
              <div className="table-wrap">
                <table>
                  <thead>
                    <tr>
                      <th>{t("overview.what")}</th>
                      <th>{t("overview.item")}</th>
                      <th>{t("overview.due")}</th>
                      <th>{t("overview.state")}</th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.renewals.map((r) => (
                      <tr key={`${r.kind}-${r.id}`}>
                        <td>{t(`overview.kind.${r.kind}`)}</td>
                        <td>
                          <Link href={`${renewalHref[r.kind]}/${r.id}`}>
                            <strong>{r.label}</strong>
                          </Link>
                          <div className="muted small">{r.number}</div>
                        </td>
                        <td className="nowrap">{date(r.date)}</td>
                        <td>
                          <ExpiryBadge expiry={r.expiry} />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>

          <div className="grid">
            <section className="card">
              <h2 className="section-title">{t("overview.faults")}</h2>
              {data.tickets.length === 0 ? (
                <p className="muted">{t("overview.noFault")}</p>
              ) : (
                <ul className="history">
                  {data.tickets.map((k) => (
                    <li key={k.id}>
                      <Link href={`/maintenance/${k.id}`}>
                        <strong>{k.number}</strong>
                      </Link>{" "}
                      <Badge tone={k.priority === "CRITIQUE" ? "danger" : k.priority === "HAUTE" ? "warn" : undefined}>{tm(`priority.${k.priority}`)}</Badge>{" "}
                      <Badge>{tm(`status.${k.status}`)}</Badge>
                      <div>
                        <Link href={`/it/equipment/${k.asset.id}`}>{k.asset.hostname ?? k.asset.inventory_number}</Link> · {k.asset.designation}
                      </div>
                      <div className="muted small">{k.description}</div>
                    </li>
                  ))}
                </ul>
              )}
              {session.user.modules.some((m) => m.code === "MNT") && (
                <p>
                  <Link href="/maintenance/new" className="button-link secondary">
                    {t("overview.reportFault")}
                  </Link>
                </p>
              )}
            </section>

            <section className="card">
              <h2 className="section-title">{t("overview.byType")}</h2>
              {data.equipment.by_type.length === 0 ? (
                <p className="muted">{t("equipment.empty")}</p>
              ) : (
                <table>
                  <tbody>
                    {data.equipment.by_type.map((r) => (
                      <tr key={r.it_type}>
                        <td>
                          <Link href={`/it/equipment?it_type=${r.it_type}`}>{t(`type.${r.it_type}`)}</Link>
                        </td>
                        <td className="center strong">{r.count}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
              {data.can.manage && (
                <p className="actions">
                  <Link href="/it/equipment/new" className="button-link">
                    {t("nav.new")}
                  </Link>
                  {session.user.modules.some((m) => m.code === "ACH") && hasCapability(session.user, "purchase.create") && (
                    <Link href="/procurement/new" className="button-link secondary">
                      {t("overview.purchase")}
                    </Link>
                  )}
                </p>
              )}
            </section>
          </div>
        </div>
      )}
    </>
  );
}

function Kpi({ label, value, hint, href, tone }: { label: string; value: number | string; hint?: string; href: string; tone?: string }) {
  return (
    <section className="card" aria-label={label}>
      <p className="muted small">{label}</p>
      <p className={`kpi${tone === "danger" ? " alert-text" : ""}`}>
        <Link href={href}>{value}</Link>
      </p>
      {hint && <p className="muted small">{hint}</p>}
    </section>
  );
}
