"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { parseNumber } from "@/lib/procurement";
import { inventoryApi, type InventoryDetail as Detail } from "@/lib/stockops";
import { Alerts, Fact, toDate } from "../common/ui";
import { useSession } from "../useSession";
import { InventoryBadge } from "./InventoryList";
import { StockNav } from "./StockNav";

type Draft = Record<number, { qty: string; reason: string }>;

/** Fiche d'inventaire : comptage, écarts valorisés, soumission et validation (US-702 à US-704). */
export function InventoryDetail({ id }: { id: number }) {
  const t = useTranslations("StockOps");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [draft, setDraft] = useState<Draft>({});
  const [comment, setComment] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  const load = (d: Detail) => {
    setDetail(d);
    setDraft(Object.fromEntries(d.lines.map((l) => [l.id, { qty: l.qty_counted === null ? "" : String(l.qty_counted), reason: l.variance_reason ?? "" }])));
  };

  useEffect(() => {
    if (!ctx) return;
    inventoryApi.get(ctx, id).then(load).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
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
  const usd = (v: number) => format.number(v, "usd");

  const run = async (action: () => Promise<Detail>, message: string) => {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      load(await action());
      setNotice(message);
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    } finally {
      setPending(false);
    }
  };
  const counts = () =>
    d.lines.map((l) => ({ line_id: l.id, qty_counted: draft[l.id]?.qty.trim() ? parseNumber(draft[l.id].qty) : null, variance_reason: draft[l.id]?.reason || null }));
  const liveVariance = (lineId: number, theoretical: number) => {
    const v = draft[lineId]?.qty.trim();
    return v ? parseNumber(v) - theoretical : null;
  };

  return (
    <>
      <StockNav user={session.user} />
      <p>
        <Link href="/stock/inventories">← {t("inventories.back")}</Link>
      </p>
      <h1>
        {d.number} <InventoryBadge status={d.status} />
      </h1>
      <div className="card">
        <dl className="facts">
          <Fact label={t("warehouse")}>{d.warehouse.code} – {d.warehouse.name}</Fact>
          <Fact label={t("inventories.type")}>{t(`inventoryType.${d.inventory_type}`)}</Fact>
          <Fact label={t("inventories.openedBy")}>{d.created_by}</Fact>
          <Fact label={t("inventories.started")}>{format.dateTime(toDate(d.started_at), "withTime")}</Fact>
          {d.validated_by && <Fact label={t("inventories.validatedBy")}>{d.validated_by}</Fact>}
          <Fact label={t("inventories.progress")}>{t("inventories.counted", { counted: d.totals.counted, lines: d.totals.lines })}</Fact>
          <Fact label={t("inventories.varianceValue")}>
            <strong className={d.totals.value < 0 ? "alert-text" : undefined}>{usd(d.totals.value)}</strong>
            <div className="small muted">{t("inventories.absValue", { value: usd(d.totals.abs_value) })}</div>
          </Fact>
        </dl>
        {d.warehouse_frozen && <p className="small alert-text">{t("inventories.frozen")}</p>}
        {d.notes && <p className="small">{d.notes}</p>}
        {d.status_reason && <p className="small"><strong>{t("inventories.reason")}</strong> {d.status_reason}</p>}
      </div>
      <Alerts error={error} notice={notice} />

      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th>{t("product")}</th>
              <th>{t("lot")}</th>
              <th className="num">{t("inventories.theoretical")}</th>
              <th className="num">{t("inventories.countedQty")}</th>
              <th className="num">{t("inventories.variance")}</th>
              <th>{t("inventories.varianceReason")}</th>
            </tr>
          </thead>
          <tbody>
            {d.lines.map((l) => {
              const variance = d.can.count ? liveVariance(l.id, l.qty_theoretical) : l.variance;
              return (
                <tr key={l.id}>
                  <td>
                    {l.product.code}
                    <div className="small muted">{l.product.name}</div>
                  </td>
                  <td>
                    {l.lot_number}
                    {l.expiry_date && <div className="small muted">{format.dateTime(toDate(l.expiry_date), "short")}</div>}
                  </td>
                  <td className="num">{qty(l.qty_theoretical)} {l.product.unit_code}</td>
                  <td className="num">
                    {d.can.count ? (
                      <input inputMode="decimal" aria-label={t("inventories.countOf", { product: l.product.code, lot: l.lot_number })} value={draft[l.id]?.qty ?? ""}
                        onChange={(e) => setDraft((x) => ({ ...x, [l.id]: { ...x[l.id], qty: e.target.value } }))} />
                    ) : l.qty_counted === null ? "—" : qty(l.qty_counted)}
                  </td>
                  <td className={`num${variance ? " alert-text" : ""}`}>
                    {variance === null ? "—" : variance === 0 ? "0" : `${variance > 0 ? "+" : ""}${qty(variance)}`}
                    {!d.can.count && l.variance_value ? <div className="small muted">{usd(l.variance_value)}</div> : null}
                  </td>
                  <td>
                    {d.can.count ? (
                      <input aria-label={t("inventories.reasonOf", { product: l.product.code, lot: l.lot_number })} value={draft[l.id]?.reason ?? ""}
                        required={!!variance} onChange={(e) => setDraft((x) => ({ ...x, [l.id]: { ...x[l.id], reason: e.target.value } }))} />
                    ) : (l.variance_reason ?? "")}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>

      {(d.can.count || d.can.cancel) && (
        <div className="actions">
          {d.can.count && (
            <button type="button" className="secondary" disabled={pending} onClick={() => void run(() => inventoryApi.count(session, d.id, counts()), t("inventories.saved"))}>
              {t("inventories.save")}
            </button>
          )}
          {d.can.submit && (
            <button type="button" disabled={pending}
              onClick={() => void run(async () => { await inventoryApi.count(session, d.id, counts()); return inventoryApi.submit(session, d.id); }, t("inventories.submitted"))}>
              {t("inventories.submit")}
            </button>
          )}
        </div>
      )}

      {d.validation_blocked && <p className="card small">{t("inventories.sod")}</p>}
      {d.can.validate && (
        <section className="card actions-card">
          <h2>{t("inventories.validateTitle")}</h2>
          <p className="small muted">
            {t("inventories.validateIntro")}{" "}
            {d.totals.abs_value > d.finance_threshold && !d.can.finance && t("inventories.financeNeeded", { threshold: usd(d.finance_threshold) })}
          </p>
          <label>
            {t("comment")}
            <input value={comment} onChange={(e) => setComment(e.target.value)} maxLength={1000} />
          </label>
          <div className="actions">
            <button type="button" disabled={pending} onClick={() => void run(() => inventoryApi.validate(session, d.id, "APPROUVE", comment || undefined), t("inventories.validated"))}>
              {t("inventories.approve")}
            </button>
            <button type="button" className="secondary" disabled={pending || comment.trim().length < 3}
              onClick={() => void run(() => inventoryApi.validate(session, d.id, "RENVOYE", comment), t("inventories.returned"))}>
              {t("inventories.recount")}
            </button>
          </div>
        </section>
      )}
      {d.can.cancel && (
        <details className="card">
          <summary>{t("inventories.cancel")}</summary>
          <label>
            {t("reason")}
            <input value={comment} onChange={(e) => setComment(e.target.value)} maxLength={1000} />
          </label>
          <button type="button" className="danger" disabled={pending || comment.trim().length < 3}
            onClick={() => void run(() => inventoryApi.cancel(session, d.id, comment), t("inventories.cancelled"))}>
            {t("inventories.cancelSubmit")}
          </button>
        </details>
      )}
    </>
  );
}
