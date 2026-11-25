"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useCallback, useEffect, useState, type ReactNode } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { requestsApi, type Availability, type HistoryEvent, type RequestDetail as Detail } from "@/lib/requests";
import { useSession, type SessionContext } from "../useSession";
import { RequestNav } from "./RequestNav";
import { StatusBadge } from "./StatusBadge";

type Run = (action: () => Promise<Detail>) => Promise<boolean>;

/** Fiche d'une demande : lignes, réservations, expéditions, historique et actions permises. */
export function RequestDetail({ id }: { id: number }) {
  const t = useTranslations("Requests");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [history, setHistory] = useState<HistoryEvent[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  const load = useCallback(
    (session: SessionContext) => {
      requestsApi.show(session, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
      requestsApi.history(session, id).then(setHistory).catch(() => setHistory([]));
    },
    [id, t],
  );

  useEffect(() => {
    if (ctx) load(ctx);
  }, [ctx, load]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  const run: Run = async (action) => {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      const updated = await action();
      setDetail(updated);
      setNotice(t("detail.saved", { number: updated.number, status: t(`status.${updated.status}`) }));
      requestsApi.history(session, id).then(setHistory).catch(() => undefined);
      return true;
    } catch (e) {
      setError(
        e instanceof ApiError ? (e.code === "STOCK_CHANGED" ? t("decide.proposalUpdated") : e.userMessage) : t("networkError"),
      );
      if (e instanceof ApiError && (e.code === "VERSION" || e.code === "STOCK_CHANGED")) load(session);
      return false;
    } finally {
      setPending(false);
    }
  };

  if (detail === null) {
    return (
      <>
        <RequestNav user={session.user} current={null} />
        {error ? <p role="alert" className="form-error">{error}</p> : <p className="muted">{t("loading")}</p>}
      </>
    );
  }

  const d = detail;
  const date = (value: string | null) => (value ? format.dateTime(new Date(`${value}T00:00:00`), "short") : "—");
  const qty = (n: number | null) => (n === null ? "—" : format.number(n, "quantity"));

  return (
    <>
      <RequestNav user={session.user} current={null} />
      <p>
        <Link href="/requests">← {t("detail.back")}</Link>
      </p>
      <h1>
        {d.number} <StatusBadge status={d.status} />
        {d.priority !== "NORMALE" && <span className="badge warn">{t(`priority.${d.priority}`)}</span>}
      </h1>
      {d.current_step && (
        <p className="muted">{t("detail.step", { order: d.current_step.order, count: d.current_step.count, role: d.current_step.role.name })}</p>
      )}

      <div className="card">
        <dl className="facts">
          <Fact label={t("detail.requester")}>{d.requester.full_name}</Fact>
          <Fact label={t("detail.department")}>
            {d.department.name} ({d.organization.code})
          </Fact>
          <Fact label={t("detail.site")}>{d.destination_site.name}</Fact>
          <Fact label={t("detail.warehouse")}>{d.preferred_warehouse ? `${d.preferred_warehouse.code} – ${d.preferred_warehouse.name}` : "—"}</Fact>
          <Fact label={t("detail.neededBy")}>{date(d.needed_by)}</Fact>
          <Fact label={t("detail.amount")}>{format.number(d.estimated_amount, "usd")}</Fact>
          {d.justification && <Fact label={t("detail.justification")}>{d.justification}</Fact>}
          {d.allow_partial && <Fact label={t("detail.partial")}>✓</Fact>}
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

      <Actions detail={d} ctx={session} run={run} pending={pending} />

      <h2>{t("detail.items")}</h2>
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th>{t("detail.product")}</th>
              <th className="num">{t("detail.requested")}</th>
              <th className="num">{t("detail.approved")}</th>
              <th className="num">{t("detail.reserved")}</th>
              <th className="num">{t("detail.shipped")}</th>
              <th className="num">{t("detail.received")}</th>
              <th>{t("detail.source")}</th>
            </tr>
          </thead>
          <tbody>
            {d.items.map((i) => (
              <tr key={i.id}>
                <td>
                  <strong>{i.product.name}</strong>
                  <div className="muted small">
                    {i.product.code} · {i.product.unit_code}
                    {i.comment && ` · ${i.comment}`}
                  </div>
                  {i.reservations.filter((r) => r.status === "ACTIVE").map((r) => (
                    <div key={`${r.lot_number}-${r.expires_at}`} className="muted small">
                      {t("detail.reservedLot", {
                        lot: r.lot_number === "SANS-LOT" ? t("detail.noLot") : r.lot_number,
                        expiry: r.expiry_date ? date(r.expiry_date) : t("detail.noExpiry"),
                        qty: qty(r.quantity),
                      })}
                      {r.expires_at && ` · ${t("detail.reservedUntil", { date: format.dateTime(new Date(r.expires_at), "withTime") })}`}
                    </div>
                  ))}
                </td>
                <td className="num">{qty(i.qty_requested)}</td>
                <td className="num">{qty(i.qty_approved)}</td>
                <td className="num">{qty(i.qty_reserved)}</td>
                <td className="num">{qty(i.qty_shipped)}</td>
                <td className="num">{qty(i.qty_received)}</td>
                <td>{i.source_warehouse?.code ?? "—"}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      {d.shipments.length > 0 && (
        <>
          <h2>{t("detail.shipments")}</h2>
          <ul>
            {d.shipments.map((s) => (
              <li key={s.id}>
                <strong>{s.number}</strong> · {t(`shipmentStatus.${s.status}` as "shipmentStatus.LIVREE")}
                {s.carrier && ` · ${t("detail.carrierIs", { name: s.carrier })}`}
                {s.waybill_number && ` · ${t("detail.waybillIs", { number: s.waybill_number })}`}
                {s.dispatched_at && ` · ${format.dateTime(new Date(s.dispatched_at), "withTime")}`}
              </li>
            ))}
          </ul>
        </>
      )}

      <h2>{t("detail.history")}</h2>
      {history.length === 0 ? (
        <p className="muted">{t("detail.noHistory")}</p>
      ) : (
        <ol className="history">
          {history.map((e, n) => (
            <li key={n}>
              <span className="muted small">{format.dateTime(new Date(e.at), "withTime")}</span>{" "}
              {e.kind === "DECISION" && e.decision && e.step ? (
                <strong>
                  {t(`decision.${e.decision}`)} – {t("detail.stepN", { order: e.step.order, role: e.step.role.name })}
                </strong>
              ) : (
                e.to_status && <StatusBadge status={e.to_status} />
              )}{" "}
              <span className="muted">{t("detail.by", { name: e.by.full_name })}</span>
              {e.comment && <div className="small"><em>{e.comment}</em></div>}
            </li>
          ))}
        </ol>
      )}
    </>
  );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div>
      <dt className="muted small">{label}</dt>
      <dd>{children}</dd>
    </div>
  );
}

type ActionProps = { detail: Detail; ctx: SessionContext; run: Run; pending: boolean };

/** Actions permises à l'utilisateur sur la demande, d'après « can » renvoyé par l'API. */
function Actions({ detail: d, ctx, run, pending }: ActionProps) {
  const t = useTranslations("Requests");
  const [reason, setReason] = useState("");
  const [carrier, setCarrier] = useState("");
  const [waybill, setWaybill] = useState("");
  const [received, setReceived] = useState<Record<number, { qty: string; reason: string }>>({});

  const any = Object.values(d.can).some(Boolean);
  if (!any) return null;

  return (
    <section className="card actions-card">
      <h2>{t("actions.title")}</h2>

      {(d.can.edit || d.can.submit) && (
        <div className="actions">
          {d.can.edit && (
            <Link href={`/requests/${d.id}/edit`} className="button-link secondary">
              {t("actions.edit")}
            </Link>
          )}
          {d.can.submit && (
            <button type="button" disabled={pending} onClick={() => run(() => requestsApi.submit(ctx, d.id, d.version))}>
              {t("actions.submit")}
            </button>
          )}
        </div>
      )}

      {d.can.decide && d.current_step && <DecisionPanel detail={d} ctx={ctx} run={run} pending={pending} />}

      {d.can.prepare && (
        <div className="actions">
          <button type="button" disabled={pending} onClick={() => run(() => requestsApi.prepare(ctx, d.id, d.version))}>
            {t("actions.prepare")}
          </button>
        </div>
      )}

      {d.can.ship && (
        <form
          className="form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => requestsApi.ship(ctx, d.id, d.version, { carrier: carrier.trim() || undefined, waybill_number: waybill.trim() || undefined }));
          }}
        >
          <p className="muted wide">{t("actions.shipIntro")}</p>
          <label>
            {t("detail.carrier")}
            <input value={carrier} onChange={(e) => setCarrier(e.target.value)} />
          </label>
          <label>
            {t("detail.waybill")}
            <input value={waybill} onChange={(e) => setWaybill(e.target.value)} />
          </label>
          <div className="actions wide">
            <button type="submit" disabled={pending}>
              {t("actions.ship")}
            </button>
          </div>
        </form>
      )}

      {d.can.receive && (
        <form
          className="form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            const lines = d.items.map((i) => {
              const r = received[i.id];
              const value = r ? Number(r.qty.replace(",", ".")) : i.qty_shipped;
              return { item_id: i.id, qty_received: value, reason: r?.reason.trim() || undefined };
            });
            void run(() => requestsApi.receipt(ctx, d.id, d.version, { lines }));
          }}
        >
          <p className="muted wide">{t("actions.receiptIntro")}</p>
          {d.items.map((i) => {
            const r = received[i.id] ?? { qty: String(i.qty_shipped), reason: "" };
            const gap = Number(r.qty.replace(",", ".")) < i.qty_shipped;
            return (
              <fieldset key={i.id} className="line wide">
                <legend>{i.product.name}</legend>
                <label>
                  {t("detail.received")} <span className="muted small">/ {i.qty_shipped}</span>
                  <input
                    inputMode="decimal"
                    aria-label={`${t("detail.received")} ${i.product.code}`}
                    value={r.qty}
                    onChange={(e) => setReceived((all) => ({ ...all, [i.id]: { ...r, qty: e.target.value } }))}
                  />
                </label>
                {gap && (
                  <label className="grow">
                    {t("actions.gapReason")}
                    <input required value={r.reason} onChange={(e) => setReceived((all) => ({ ...all, [i.id]: { ...r, reason: e.target.value } }))} />
                  </label>
                )}
              </fieldset>
            );
          })}
          <div className="actions wide">
            <button type="submit" disabled={pending}>
              {t("actions.receipt")}
            </button>
          </div>
        </form>
      )}

      {(d.can.cancel || d.can.close) && (
        <form
          className="form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void run(() =>
              d.can.cancel ? requestsApi.cancel(ctx, d.id, d.version, reason.trim()) : requestsApi.close(ctx, d.id, d.version, reason.trim() || undefined),
            );
          }}
        >
          <label className="wide">
            {d.can.cancel ? t("actions.cancelReason") : t("actions.closeReason")}
            <input required={d.can.cancel} minLength={d.can.cancel ? 3 : undefined} value={reason} onChange={(e) => setReason(e.target.value)} />
          </label>
          <div className="actions wide">
            <button type="submit" className="secondary" disabled={pending || (d.can.cancel && reason.trim().length < 3)}>
              {d.can.cancel ? t("actions.cancel") : t("actions.close")}
            </button>
          </div>
        </form>
      )}
    </section>
  );
}

/**
 * Décision du valideur. À la dernière étape, l'allocation proposée (FEFO,
 * entrepôt par entrepôt) peut être ajustée avant l'approbation.
 */
function DecisionPanel({ detail: d, ctx, run, pending }: ActionProps) {
  const t = useTranslations("Requests");
  const format = useFormatter();
  const step = d.current_step!;
  const [comment, setComment] = useState("");
  const [allowPartial, setAllowPartial] = useState(d.allow_partial);
  const [availability, setAvailability] = useState<Availability[] | null>(null);
  const [allocation, setAllocation] = useState<Record<number, { warehouse_id: number | ""; quantity: string }>>({});

  useEffect(() => {
    if (!step.is_last) return;
    requestsApi
      .availability(ctx, d.id)
      .then((rows) => {
        setAvailability(rows);
        setAllocation(
          Object.fromEntries(
            rows.map((r) => [r.item_id, { warehouse_id: r.proposal?.warehouse_id ?? "", quantity: String(r.proposal?.quantity ?? 0) }]),
          ),
        );
      })
      .catch(() => setAvailability([]));
  }, [ctx, d, step.is_last]);

  const decide = (decision: "APPROUVE" | "REJETE" | "RENVOYE") =>
    run(() =>
      requestsApi.decide(ctx, d.id, d.version, {
        decision,
        comment: comment.trim() || undefined,
        allow_partial: step.is_last ? allowPartial : undefined,
        allocation:
          decision === "APPROUVE" && step.is_last
            ? Object.entries(allocation)
                .filter(([, a]) => a.warehouse_id !== "")
                .map(([item, a]) => ({ item_id: Number(item), warehouse_id: Number(a.warehouse_id), quantity: Number(a.quantity.replace(",", ".")) || 0 }))
            : undefined,
      }),
    );
  const needsReason = comment.trim().length < 3;

  return (
    <div className="form-grid">
      <h3 className="wide">{t("decide.title")}</h3>
      <p className="muted wide">
        {t("decide.intro", { order: step.order, count: step.count, role: step.role.name })} {step.is_last && t("decide.finalIntro")}
      </p>

      {step.is_last && availability !== null && (
        <div className="table-wrap wide">
          <table>
            <thead>
              <tr>
                <th>{t("detail.product")}</th>
                <th className="num">{t("detail.requested")}</th>
                <th>{t("decide.warehouse")}</th>
                <th className="num">{t("decide.toServe")}</th>
              </tr>
            </thead>
            <tbody>
              {availability.map((row) => {
                const a = allocation[row.item_id] ?? { warehouse_id: "", quantity: "0" };
                const set = (patch: Partial<typeof a>) => setAllocation((all) => ({ ...all, [row.item_id]: { ...a, ...patch } }));
                return (
                  <tr key={row.item_id}>
                    <td>
                      {row.product.name}
                      <div className="muted small">{row.product.code}</div>
                    </td>
                    <td className="num">{format.number(row.qty_requested, "quantity")}</td>
                    <td>
                      <select
                        aria-label={`${t("decide.warehouse")} ${row.product.code}`}
                        value={a.warehouse_id}
                        onChange={(e) => {
                          const wid = e.target.value === "" ? "" : Number(e.target.value);
                          const stock = row.warehouses.find((w) => w.id === wid)?.qty_available ?? 0;
                          set({ warehouse_id: wid, quantity: String(Math.min(stock, row.qty_requested)) });
                        }}
                      >
                        <option value="">{row.warehouses.every((w) => w.qty_available <= 0) ? t("decide.noStock") : "—"}</option>
                        {row.warehouses.map((w) => (
                          <option key={w.id} value={w.id}>
                            {w.code} · {t("decide.available", { qty: format.number(w.qty_available, "quantity") })}
                          </option>
                        ))}
                      </select>
                    </td>
                    <td className="num">
                      <input
                        inputMode="decimal"
                        aria-label={`${t("decide.toServe")} ${row.product.code}`}
                        value={a.quantity}
                        onChange={(e) => set({ quantity: e.target.value })}
                        disabled={a.warehouse_id === ""}
                      />
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
      {step.is_last && (
        <label className="checkbox wide">
          <input type="checkbox" checked={allowPartial} onChange={(e) => setAllowPartial(e.target.checked)} />
          {t("decide.allowPartial")}
        </label>
      )}
      <label className="wide">
        {t("decide.commentRequired")}
        <input value={comment} onChange={(e) => setComment(e.target.value)} />
      </label>
      <div className="actions wide">
        <button type="button" disabled={pending} onClick={() => decide("APPROUVE")}>
          {t("decide.approve")}
        </button>
        <button type="button" className="secondary" disabled={pending || needsReason} onClick={() => decide("RENVOYE")}>
          {t("decide.return")}
        </button>
        <button type="button" className="secondary" disabled={pending || needsReason} onClick={() => decide("REJETE")}>
          {t("decide.reject")}
        </button>
      </div>
    </div>
  );
}
