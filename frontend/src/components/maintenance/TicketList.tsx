"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { TICKET_STATUSES, maintenanceApi, type TicketSummary, type TicketView } from "@/lib/maintenance";
import { Alerts } from "../common/ui";
import { useSession } from "../useSession";
import { MaintenanceNav, PriorityBadge, TicketBadge } from "./MaintenanceNav";

/** Tickets : en cours, mes interventions, à valider, mes signalements, tous. */
export function TicketList({ view }: { view: TicketView }) {
  const t = useTranslations("Maintenance");
  const format = useFormatter();
  const ctx = useSession();
  const [status, setStatus] = useState("");
  const [q, setQ] = useState("");
  const [rows, setRows] = useState<TicketSummary[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    const timer = setTimeout(() => {
      maintenanceApi
        .tickets(ctx, { view, status, q: q.trim() })
        .then((r) => {
          setRows(r.data);
          setCursor(r.next_cursor);
        })
        .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }, q ? 300 : 0);
    return () => clearTimeout(timer);
  }, [ctx, view, status, q, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  async function loadMore() {
    if (!cursor) return;
    const r = await maintenanceApi.tickets(session, { view, status, q: q.trim(), cursor });
    setRows((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  return (
    <>
      <MaintenanceNav user={session.user} current={view} />
      <h1>{t(`views.${view}`)}</h1>
      <p className="muted">{t(`viewIntro.${view}`)}</p>
      <div className="filters">
        <label>
          {t("list.search")}
          <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("list.searchPlaceholder")} />
        </label>
        <label>
          {t("list.statusFilter")}
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("list.allStatuses")}</option>
            {TICKET_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`status.${s}`)}
              </option>
            ))}
          </select>
        </label>
      </div>
      <Alerts error={error} />
      {rows === null ? (
        <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("list.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("list.number")}</th>
                <th>{t("list.target")}</th>
                <th>{t("list.problem")}</th>
                <th>{t("list.technician")}</th>
                <th>{t("list.reported")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id}>
                  <td>
                    <Link href={`/maintenance/${r.id}`}>
                      <strong>{r.number}</strong>
                    </Link>
                    <div>
                      <TicketBadge status={r.status} /> <PriorityBadge priority={r.priority} />
                    </div>
                  </td>
                  <td>
                    {r.target.code}
                    <div className="muted small">
                      {t(`kind.${r.target.kind}`)} · {r.target.label}
                    </div>
                  </td>
                  <td>
                    {r.description}
                    <div className="muted small">{t(`type.${r.ticket_type}`)}</div>
                  </td>
                  <td>{r.technician?.full_name ?? r.external_provider ?? <span className="muted">{t("list.notAssigned")}</span>}</td>
                  <td>
                    {format.dateTime(new Date(r.created_at), "withTime")}
                    <div className="muted small">{r.reported_by.full_name}</div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {cursor && (
        <p>
          <button type="button" className="secondary" onClick={loadMore}>
            {t("list.loadMore")}
          </button>
        </p>
      )}
    </>
  );
}
