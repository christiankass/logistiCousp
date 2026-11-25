"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { REQUEST_STATUSES, requestsApi, type RequestSummary, type RequestView } from "@/lib/requests";
import { useSession } from "../useSession";
import { RequestNav } from "./RequestNav";
import { StatusBadge } from "./StatusBadge";

/** Liste des demandes visibles, filtrée par vue (mes demandes, à valider, à préparer). */
export function RequestList({ view }: { view: RequestView }) {
  const t = useTranslations("Requests");
  const format = useFormatter();
  const ctx = useSession();
  const [status, setStatus] = useState("");
  const [q, setQ] = useState("");
  const [rows, setRows] = useState<RequestSummary[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    const timer = setTimeout(() => {
      requestsApi
        .list(ctx, { view, status, q: q.trim() })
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
    const r = await requestsApi.list(session, { view, status, q: q.trim(), cursor });
    setRows((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  return (
    <>
      <RequestNav user={session.user} current={view} />
      <h1>{t(`nav.${view}`)}</h1>
      <p className="muted">{t("list.intro")}</p>

      <div className="filters">
        <label>
          {t("list.search")}
          <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("list.searchPlaceholder")} />
        </label>
        <label>
          {t("list.statusFilter")}
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("list.allStatuses")}</option>
            {REQUEST_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`status.${s}`)}
              </option>
            ))}
          </select>
        </label>
      </div>

      {error && (
        <p role="alert" className="form-error">
          {error}
        </p>
      )}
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
                <th>{t("list.department")}</th>
                <th>{t("list.requester")}</th>
                <th>{t("list.neededBy")}</th>
                <th className="num">{t("list.lines")}</th>
                <th className="num">{t("list.amount")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id}>
                  <td>
                    <Link href={`/requests/${r.id}`}>
                      <strong>{r.number}</strong>
                    </Link>
                    <div>
                      <StatusBadge status={r.status} />
                      {r.priority !== "NORMALE" && <span className="badge warn">{t(`priority.${r.priority}`)}</span>}
                    </div>
                  </td>
                  <td>
                    {r.department.name}
                    <div className="muted small">{r.organization.code}</div>
                  </td>
                  <td>{r.requester.full_name}</td>
                  <td>{r.needed_by ? format.dateTime(new Date(`${r.needed_by}T00:00:00`), "short") : "—"}</td>
                  <td className="num">{r.items_count}</td>
                  <td className="num">{format.number(r.estimated_amount, "usd")}</td>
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
