"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { parseNumber } from "@/lib/procurement";
import { transferApi, type TransferDetail as Detail } from "@/lib/stockops";
import { Alerts, Badge, Fact, toDate } from "../common/ui";
import { useSession } from "../useSession";
import { StockNav } from "./StockNav";
import { TransferBadge } from "./TransferList";

/** Fiche de transfert : validation, expédition, réception avec écarts (US-601 à US-603). */
export function TransferDetail({ id }: { id: number }) {
  const t = useTranslations("StockOps");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [received, setReceived] = useState<Record<number, { qty: string; reason: string }>>({});
  const [comment, setComment] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  const load = (d: Detail) => {
    setDetail(d);
    setReceived(Object.fromEntries(d.lines.map((l) => [l.id, { qty: String(l.qty_received ?? l.qty_shipped), reason: l.discrepancy_reason ?? "" }])));
  };

  useEffect(() => {
    if (!ctx) return;
    transferApi.get(ctx, id).then(load).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, id, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;
  if (detail === null) {
    return (
      <>
        <StockNav user={session.user} />
        {error ? <Alerts error={error} /> : <p className="muted">{t("loading")}</p>}
      </>
    );
  }
  const d = detail;
  const qty = (v: number) => format.number(v, "quantity");
  const when = (v: string | null) => (v ? format.dateTime(toDate(v), "withTime") : "—");

  const run = async (action: () => Promise<Detail>, message: string) => {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      load(await action());
      setNotice(message);
      setComment("");
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    } finally {
      setPending(false);
    }
  };
  const gap = (lineId: number, shipped: number) => {
    const v = received[lineId]?.qty.trim();
    return v ? parseNumber(v) - shipped : 0;
  };

  return (
    <>
      <StockNav user={session.user} />
      <p>
        <Link href="/stock/transfers">← {t("transfers.back")}</Link>
      </p>
      <h1>
        {d.number} <TransferBadge status={d.status} /> {d.late && <Badge tone="danger">{t("transfers.lateBadge")}</Badge>}
      </h1>
      <div className="card">
        <dl className="facts">
          <Fact label={t("transfers.from")}>{d.source.organization_code} · {d.source.code} – {d.source.name}</Fact>
          <Fact label={t("transfers.to")}>{d.destination.organization_code} · {d.destination.code} – {d.destination.name}</Fact>
          <Fact label={t("transfers.createdBy")}>{d.created_by}</Fact>
          {d.validated_by && <Fact label={t("transfers.validatedBy")}>{d.validated_by}</Fact>}
          <Fact label={t("transfers.shipped")}>{when(d.shipped_at)}{d.shipped_by && <div className="small muted">{d.shipped_by}</div>}</Fact>
          <Fact label={t("transfers.received")}>{when(d.received_at)}{d.received_by && <div className="small muted">{d.received_by}</div>}</Fact>
        </dl>
        {d.notes && <p className="small">{d.notes}</p>}
        {d.status_reason && <p className="small"><strong>{t("reason")}</strong> {d.status_reason}</p>}
      </div>
      <Alerts error={error} notice={notice} />

      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th>{t("product")}</th>
              <th>{t("lot")}</th>
              <th className="num">{t("transfers.qtyShipped")}</th>
              <th className="num">{t("transfers.qtyReceived")}</th>
              <th>{t("transfers.discrepancy")}</th>
            </tr>
          </thead>
          <tbody>
            {d.lines.map((l) => (
              <tr key={l.id}>
                <td>
                  {l.product.code}
                  <div className="small muted">{l.product.name}</div>
                </td>
                <td>
                  {l.lot_number}
                  {l.expiry_date && <div className="small muted">{format.dateTime(toDate(l.expiry_date), "short")}</div>}
                </td>
                <td className="num">{qty(l.qty_shipped)} {l.product.unit_code}</td>
                <td className="num">
                  {d.can.receive ? (
                    <input inputMode="decimal" aria-label={t("transfers.receivedOf", { product: l.product.code, lot: l.lot_number })} value={received[l.id]?.qty ?? ""}
                      onChange={(e) => setReceived((x) => ({ ...x, [l.id]: { ...x[l.id], qty: e.target.value } }))} />
                  ) : l.qty_received === null ? "—" : (
                    <span className={l.qty_received !== l.qty_shipped ? "alert-text" : undefined}>{qty(l.qty_received)}</span>
                  )}
                </td>
                <td>
                  {d.can.receive ? (
                    gap(l.id, l.qty_shipped) !== 0 && (
                      <input aria-label={t("transfers.reasonOf", { product: l.product.code, lot: l.lot_number })} required value={received[l.id]?.reason ?? ""}
                        placeholder={t("transfers.reasonPlaceholder")} onChange={(e) => setReceived((x) => ({ ...x, [l.id]: { ...x[l.id], reason: e.target.value } }))} />
                    )
                  ) : (l.discrepancy_reason ?? "")}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      {d.validation_blocked && <p className="card small">{t("transfers.sod")}</p>}
      <div className="actions">
        {d.can.submit && (
          <button type="button" disabled={pending} onClick={() => void run(() => transferApi.submit(session, d.id), t("transfers.submitted"))}>
            {t("transfers.submitForValidation")}
          </button>
        )}
        {d.can.ship && (
          <button type="button" disabled={pending} onClick={() => void run(() => transferApi.ship(session, d.id), t("transfers.shippedNotice"))}>
            {t("transfers.ship")}
          </button>
        )}
        {d.can.receive && (
          <button type="button" disabled={pending} onClick={() => void run(() => transferApi.receive(session, d.id, d.lines.map((l) => ({
            line_id: l.id, qty_received: parseNumber(received[l.id]?.qty || "0"), discrepancy_reason: received[l.id]?.reason || undefined,
          }))), t("transfers.receivedNotice"))}>
            {t("transfers.receive")}
          </button>
        )}
      </div>
      {(d.can.validate || d.can.cancel) && (
        <section className="card actions-card">
          <label>
            {t("comment")}
            <input value={comment} onChange={(e) => setComment(e.target.value)} maxLength={1000} />
          </label>
          <div className="actions">
            {d.can.validate && (
              <>
                <button type="button" disabled={pending} onClick={() => void run(() => transferApi.validate(session, d.id, "APPROUVE", comment || undefined), t("transfers.validated"))}>
                  {t("transfers.approve")}
                </button>
                <button type="button" className="secondary" disabled={pending || comment.trim().length < 3}
                  onClick={() => void run(() => transferApi.validate(session, d.id, "REJETE", comment), t("transfers.rejected"))}>
                  {t("transfers.reject")}
                </button>
              </>
            )}
            {d.can.cancel && (
              <button type="button" className="danger" disabled={pending || comment.trim().length < 3}
                onClick={() => void run(() => transferApi.cancel(session, d.id, comment), t("transfers.cancelled"))}>
                {t("transfers.cancel")}
              </button>
            )}
          </div>
        </section>
      )}
    </>
  );
}
