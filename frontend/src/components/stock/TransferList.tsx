"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { TRANSFER_VIEWS, transferApi, type TransferStatus, type TransferSummary, type TransferView } from "@/lib/stockops";
import { Alerts, Badge, toDate } from "../common/ui";
import { useSession } from "../useSession";
import { StockNav } from "./StockNav";

const tone: Partial<Record<TransferStatus, string>> = { A_VALIDER: "warn", EXPEDIE: "warn", RECU: "ok", RECU_AVEC_ECART: "danger" };

export function TransferBadge({ status }: { status: TransferStatus }) {
  const t = useTranslations("StockOps.transferStatus");
  return <Badge tone={tone[status]}>{t(status)}</Badge>;
}

/** Transferts entre entrepôts : sortants, à réceptionner, à valider, en retard (US-604). */
export function TransferList({ initialView = "all" }: { initialView?: TransferView }) {
  const t = useTranslations("StockOps");
  const format = useFormatter();
  const ctx = useSession();
  const [view, setView] = useState<TransferView>(initialView);
  const [rows, setRows] = useState<TransferSummary[] | null>(null);
  const [canCreate, setCanCreate] = useState(false);
  const [lateDays, setLateDays] = useState(5);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    setRows(null);
    transferApi
      .list(ctx, { view })
      .then((r) => {
        setRows(r.data);
        setCanCreate(r.can.create);
        setLateDays(r.late_days);
      })
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, view, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;

  return (
    <>
      <StockNav user={ctx.user} />
      <h1>{t("transfers.title")}</h1>
      <p className="muted">{t("transfers.intro")}</p>
      {canCreate && (
        <p>
          <Link href="/stock/transfers/new" className="button-link">
            {t("transfers.new")}
          </Link>
        </p>
      )}
      <div className="filters" role="group" aria-label={t("transfers.views")}>
        {TRANSFER_VIEWS.map((v) => (
          <button key={v} type="button" className={view === v ? undefined : "secondary"} aria-pressed={view === v} onClick={() => setView(v)}>
            {v === "late" ? t("transfers.view.late", { days: lateDays }) : t(`transfers.view.${v}`)}
          </button>
        ))}
      </div>
      <Alerts error={error} />
      {rows === null ? (
        <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("transfers.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("transfers.number")}</th>
                <th>{t("status")}</th>
                <th>{t("transfers.from")}</th>
                <th>{t("transfers.to")}</th>
                <th className="num">{t("transfers.lines")}</th>
                <th>{t("transfers.shipped")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id}>
                  <td>
                    <Link href={`/stock/transfers/${r.id}`}>{r.number}</Link>
                    <div className="small muted">{r.created_by}</div>
                  </td>
                  <td>
                    <TransferBadge status={r.status} /> {r.late && <Badge tone="danger">{t("transfers.lateBadge")}</Badge>}
                  </td>
                  <td>{r.source.organization_code} · {r.source.code}</td>
                  <td>{r.destination.organization_code} · {r.destination.code}</td>
                  <td className="num">{r.lines_count}</td>
                  <td>{r.shipped_at ? format.dateTime(toDate(r.shipped_at), "short") : "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}
