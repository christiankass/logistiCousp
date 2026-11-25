"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { PURCHASE_ORDER_STATUSES, procurementApi, type PurchaseOrderSummary, type PurchaseOrderView } from "@/lib/procurement";
import { useSession } from "../useSession";
import { ProcurementNav } from "./ProcurementNav";
import { PurchaseOrderBadge } from "./StatusBadges";

/** Bons de commande : tous, à valider, à réceptionner. */
export function PurchaseOrderList({ view }: { view: PurchaseOrderView }) {
  const t = useTranslations("Procurement");
  const format = useFormatter();
  const ctx = useSession();
  const [status, setStatus] = useState("");
  const [q, setQ] = useState("");
  const [rows, setRows] = useState<PurchaseOrderSummary[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    const timer = setTimeout(() => {
      procurementApi
        .orders(ctx, { view, status, q: q.trim() })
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
    const r = await procurementApi.orders(session, { view, status, q: q.trim(), cursor });
    setRows((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  return (
    <>
      <ProcurementNav user={session.user} current={view === "all" ? "orders" : view} />
      <h1>{t(`orderViews.${view}`)}</h1>
      <p className="muted">{t(`orderViewIntro.${view}`)}</p>

      <div className="filters">
        <label>
          {t("list.search")}
          <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("list.searchOrders")} />
        </label>
        <label>
          {t("list.statusFilter")}
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("list.allStatuses")}</option>
            {PURCHASE_ORDER_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`orderStatus.${s}`)}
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
        <p className="muted">{t("list.emptyOrders")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("list.number")}</th>
                <th>{t("list.supplier")}</th>
                <th>{t("list.warehouse")}</th>
                <th>{t("list.expected")}</th>
                <th className="num">{t("list.total")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id}>
                  <td>
                    <Link href={`/procurement/orders/${r.id}`}>
                      <strong>{r.number}</strong>
                    </Link>
                    <div>
                      <PurchaseOrderBadge status={r.status} />
                    </div>
                  </td>
                  <td>{r.supplier.name}</td>
                  <td>
                    {r.delivery_warehouse.code}
                    <div className="muted small">{r.organization.code}</div>
                  </td>
                  <td>{r.expected_date ? format.dateTime(new Date(`${r.expected_date}T00:00:00`), "short") : "—"}</td>
                  <td className="num">{format.number(r.total_amount, { style: "currency", currency: r.currency })}</td>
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
