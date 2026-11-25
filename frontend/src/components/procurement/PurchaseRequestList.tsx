"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { PURCHASE_REQUEST_STATUSES, procurementApi, type PurchaseRequestSummary, type PurchaseRequestView } from "@/lib/procurement";
import { useSession } from "../useSession";
import { ProcurementNav } from "./ProcurementNav";
import { PurchaseRequestBadge } from "./StatusBadges";

/** Demandes d'achat visibles : toutes, brouillons à reprendre, à valider, à commander. */
export function PurchaseRequestList({ view }: { view: PurchaseRequestView }) {
  const t = useTranslations("Procurement");
  const format = useFormatter();
  const ctx = useSession();
  const [status, setStatus] = useState("");
  const [q, setQ] = useState("");
  const [rows, setRows] = useState<PurchaseRequestSummary[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    const timer = setTimeout(() => {
      procurementApi
        .requests(ctx, { view, status, q: q.trim() })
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
    const r = await procurementApi.requests(session, { view, status, q: q.trim(), cursor });
    setRows((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  return (
    <>
      <ProcurementNav user={session.user} current={view === "all" ? "requests" : view} />
      <h1>{t(`requestViews.${view}`)}</h1>
      <p className="muted">{t(`requestViewIntro.${view}`)}</p>

      <div className="filters">
        <label>
          {t("list.search")}
          <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("list.searchRequests")} />
        </label>
        <label>
          {t("list.statusFilter")}
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("list.allStatuses")}</option>
            {PURCHASE_REQUEST_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`requestStatus.${s}`)}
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
                <th>{t("list.origin")}</th>
                <th>{t("list.createdBy")}</th>
                <th className="num">{t("list.lines")}</th>
                <th className="num">{t("list.quotations")}</th>
                <th className="num">{t("list.estimated")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id}>
                  <td>
                    <Link href={`/procurement/${r.id}`}>
                      <strong>{r.number}</strong>
                    </Link>
                    <div>
                      <PurchaseRequestBadge status={r.status} />
                    </div>
                  </td>
                  <td>
                    {r.origin_request ? (
                      <Link href={`/requests/${r.origin_request.id}`}>{t("list.fromRequest", { number: r.origin_request.number })}</Link>
                    ) : (
                      (r.department?.name ?? t("list.direct"))
                    )}
                    <div className="muted small">{r.organization.code}</div>
                  </td>
                  <td>{r.created_by.full_name}</td>
                  <td className="num">{r.items_count}</td>
                  <td className="num">{r.quotations_count}</td>
                  <td className="num">{format.number(r.estimated_amount, { style: "currency", currency: r.currency })}</td>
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
