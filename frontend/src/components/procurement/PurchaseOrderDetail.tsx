"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { parseNumber, procurementApi, type DeliveryLine, type PurchaseOrderDetail as Detail } from "@/lib/procurement";
import { useSession, type SessionContext } from "../useSession";
import { ProcurementNav } from "./ProcurementNav";
import { Fact } from "./PurchaseRequestDetail";
import { PurchaseOrderBadge } from "./StatusBadges";

type Run = (action: () => Promise<Detail>) => Promise<boolean>;

/** Fiche d'un bon de commande : lignes, validation, envoi, réceptions et entrée en stock. */
export function PurchaseOrderDetail({ id }: { id: number }) {
  const t = useTranslations("Procurement");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    procurementApi.order(ctx, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, id, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  const run: Run = async (action) => {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      const updated = await action();
      setDetail(updated);
      setNotice(t("detail.saved", { number: updated.number, status: t(`orderStatus.${updated.status}`) }));
      return true;
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
      return false;
    } finally {
      setPending(false);
    }
  };

  if (detail === null) {
    return (
      <>
        <ProcurementNav user={session.user} current={null} />
        {error ? <p role="alert" className="form-error">{error}</p> : <p className="muted">{t("loading")}</p>}
      </>
    );
  }

  const d = detail;
  const money = (n: number) => format.number(n, { style: "currency", currency: d.currency });
  const qty = (n: number) => format.number(n, "quantity");
  const date = (v: string | null) => (v ? format.dateTime(new Date(v.length === 10 ? `${v}T00:00:00` : v), "short") : "—");

  return (
    <>
      <ProcurementNav user={session.user} current={null} />
      <p>
        <Link href="/procurement/orders">← {t("po.back")}</Link>
      </p>
      <h1>
        {d.number} <PurchaseOrderBadge status={d.status} />
      </h1>

      <div className="card">
        <dl className="facts">
          <Fact label={t("po.supplier")}>{d.supplier.name}</Fact>
          <Fact label={t("po.warehouse")}>
            {d.delivery_warehouse.code} – {d.delivery_warehouse.name}
          </Fact>
          <Fact label={t("po.total")}>{money(d.total_amount)}</Fact>
          <Fact label={t("po.expected")}>{date(d.expected_date)}</Fact>
          {d.purchase_request && (
            <Fact label={t("po.request")}>
              <Link href={`/procurement/${d.purchase_request.id}`}>{d.purchase_request.number}</Link>
            </Fact>
          )}
          <Fact label={t("po.createdBy")}>{d.created_by.full_name}</Fact>
          {d.validated_by && <Fact label={t("po.validatedBy")}>{d.validated_by.full_name}</Fact>}
          {d.sent_at && <Fact label={t("po.sentAt")}>{date(d.sent_at)}</Fact>}
          {d.status_reason && <Fact label={t("po.reason")}>{d.status_reason}</Fact>}
        </dl>
      </div>

      {notice && (
        <p className="form-ok" role="status">
          {notice}
        </p>
      )}
      {error && (
        <p role="alert" className="form-error">
          {error}
        </p>
      )}

      <OrderActions detail={d} ctx={session} run={run} pending={pending} />

      <h2>{t("detail.items")}</h2>
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th>{t("detail.product")}</th>
              <th className="num">{t("po.ordered")}</th>
              <th className="num">{t("po.received")}</th>
              <th className="num">{t("po.remaining")}</th>
              <th className="num">{t("detail.unitPrice")}</th>
            </tr>
          </thead>
          <tbody>
            {d.items.map((i) => (
              <tr key={i.id}>
                <td>
                  <strong>{i.product.name}</strong>
                  <div className="muted small">
                    {i.product.code} · {i.product.unit_code}
                  </div>
                </td>
                <td className="num">{qty(i.qty_ordered)}</td>
                <td className="num">{qty(i.qty_received)}</td>
                <td className="num">{qty(i.qty_remaining)}</td>
                <td className="num">{money(i.unit_price)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      {d.can.receive && <ReceiptForm detail={d} ctx={session} run={run} pending={pending} />}

      <h2>{t("po.deliveries")}</h2>
      {d.deliveries.length === 0 ? (
        <p className="muted">{t("po.noDelivery")}</p>
      ) : (
        <ul>
          {d.deliveries.map((dl) => (
            <li key={dl.id}>
              <strong>{dl.number}</strong> · {format.dateTime(new Date(dl.received_at), "withTime")} · {t("detail.by", { name: dl.received_by_name })}
              {dl.supplier_delivery_note && ` · ${t("po.noteIs", { note: dl.supplier_delivery_note })}`}
              <ul>
                {dl.lines.map((l, n) => (
                  <li key={n} className="small">
                    {t("po.deliveredLine", {
                      product: l.product_code,
                      qty: qty(l.quantity),
                      lot: l.lot_number === "SANS-LOT" ? t("po.noLot") : l.lot_number,
                    })}
                    {l.lot_status === "QUARANTAINE" && <span className="badge warn">{t("po.quarantine")}</span>}
                    {l.qty_rejected > 0 && ` · ${t("po.rejectedLine", { qty: qty(l.qty_rejected), reason: l.rejection_reason ?? "" })}`}
                  </li>
                ))}
              </ul>
            </li>
          ))}
        </ul>
      )}
    </>
  );
}

type ActionProps = { detail: Detail; ctx: SessionContext; run: Run; pending: boolean };

function OrderActions({ detail: d, ctx, run, pending }: ActionProps) {
  const t = useTranslations("Procurement");
  const [comment, setComment] = useState("");
  const [reason, setReason] = useState("");
  if (!d.can.validate && !d.can.send && !d.can.cancel && !d.can.close) return null;

  return (
    <section className="card actions-card">
      <h2>{t("actions.title")}</h2>
      {d.can.validate && (
        <div className="form-grid">
          <p className="muted wide">{t("po.validateIntro")}</p>
          <label className="wide">
            {t("decide.comment")}
            <input value={comment} onChange={(e) => setComment(e.target.value)} />
          </label>
          <div className="actions wide">
            <button type="button" disabled={pending} onClick={() => run(() => procurementApi.approveOrder(ctx, d.id, "APPROUVE", comment.trim() || undefined))}>
              {t("po.validate")}
            </button>
            <button
              type="button"
              className="secondary"
              disabled={pending || comment.trim().length < 3}
              onClick={() => run(() => procurementApi.approveOrder(ctx, d.id, "REJETE", comment.trim()))}
            >
              {t("decide.reject")}
            </button>
          </div>
        </div>
      )}
      {d.can.send && (
        <div className="actions">
          <button type="button" disabled={pending} onClick={() => run(() => procurementApi.sendOrder(ctx, d.id))}>
            {t("po.send")}
          </button>
        </div>
      )}
      {(d.can.cancel || d.can.close) && (
        <form
          className="form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => (d.can.cancel ? procurementApi.cancelOrder(ctx, d.id, reason.trim()) : procurementApi.closeOrder(ctx, d.id, reason.trim())));
          }}
        >
          <label className="wide">
            {d.can.cancel ? t("actions.cancelReason") : t("po.closeReason")}
            <input required minLength={3} value={reason} onChange={(e) => setReason(e.target.value)} />
          </label>
          <div className="actions wide">
            <button type="submit" className="secondary" disabled={pending || reason.trim().length < 3}>
              {d.can.cancel ? t("po.cancel") : t("po.close")}
            </button>
          </div>
        </form>
      )}
    </section>
  );
}

type Entry = { qty: string; rejected: string; reason: string; lot: string; expiry: string };

/**
 * Réception d'une livraison : quantité acceptée (au plus le reste à recevoir,
 * RG-31), quantité refusée avec son motif, lot et péremption pour les
 * produits suivis par lot. Les quantités acceptées entrent en stock.
 */
function ReceiptForm({ detail: d, ctx, run, pending }: ActionProps) {
  const t = useTranslations("Procurement");
  const open = d.items.filter((i) => i.qty_remaining > 0);
  const [note, setNote] = useState("");
  const [entries, setEntries] = useState<Record<number, Entry>>(
    Object.fromEntries(open.map((i) => [i.id, { qty: String(i.qty_remaining), rejected: "", reason: "", lot: "", expiry: "" }])),
  );
  const set = (itemId: number, patch: Partial<Entry>) => setEntries((all) => ({ ...all, [itemId]: { ...all[itemId], ...patch } }));

  return (
    <form
      className="card form-grid"
      onSubmit={async (e) => {
        e.preventDefault();
        const lines: DeliveryLine[] = open
          .map((i) => ({ i, e: entries[i.id] }))
          .filter(({ e }) => parseNumber(e.qty) > 0)
          .map(({ i, e }) => ({
            purchase_order_item_id: i.id,
            quantity: parseNumber(e.qty),
            qty_rejected: e.rejected.trim() === "" ? undefined : parseNumber(e.rejected),
            rejection_reason: e.reason.trim() || undefined,
            lot_number: i.product.is_lot_tracked ? e.lot.trim() || undefined : undefined,
            expiry_date: i.product.is_lot_tracked ? e.expiry || undefined : undefined,
          }));
        const ok = await run(() => procurementApi.receive(ctx, { purchase_order_id: d.id, supplier_delivery_note: note.trim() || undefined, lines }));
        if (ok) setNote("");
      }}
    >
      <h2 className="wide">{t("receipt.title")}</h2>
      <p className="muted wide">{t("receipt.intro")}</p>
      <label className="wide">
        {t("receipt.note")}
        <input value={note} onChange={(e) => setNote(e.target.value)} />
      </label>
      {open.map((i) => {
        const e = entries[i.id];
        const rejected = e.rejected.trim() !== "" && parseNumber(e.rejected) > 0;
        return (
          <fieldset key={i.id} className="line wide">
            <legend>
              {i.product.name} <span className="muted small">({t("receipt.remaining", { qty: i.qty_remaining })})</span>
            </legend>
            <label>
              {t("receipt.accepted")}
              <input inputMode="decimal" aria-label={`${t("receipt.accepted")} ${i.product.code}`} value={e.qty} onChange={(ev) => set(i.id, { qty: ev.target.value })} />
            </label>
            <label>
              {t("receipt.rejected")}
              <input inputMode="decimal" aria-label={`${t("receipt.rejected")} ${i.product.code}`} value={e.rejected} onChange={(ev) => set(i.id, { rejected: ev.target.value })} />
            </label>
            {rejected && (
              <label className="grow">
                {t("receipt.rejectionReason")}
                <input required minLength={3} value={e.reason} onChange={(ev) => set(i.id, { reason: ev.target.value })} />
              </label>
            )}
            {i.product.is_lot_tracked && (
              <>
                <label>
                  {t("receipt.lot")}
                  <input required aria-label={`${t("receipt.lot")} ${i.product.code}`} value={e.lot} onChange={(ev) => set(i.id, { lot: ev.target.value })} />
                </label>
                <label>
                  {t("receipt.expiry")}
                  <input type="date" required={i.product.is_perishable} value={e.expiry} onChange={(ev) => set(i.id, { expiry: ev.target.value })} />
                </label>
              </>
            )}
            {i.product.requires_qc && <p className="muted small">{t("receipt.qc")}</p>}
          </fieldset>
        );
      })}
      <div className="actions wide">
        <button type="submit" disabled={pending}>
          {t("receipt.submit")}
        </button>
      </div>
    </form>
  );
}
