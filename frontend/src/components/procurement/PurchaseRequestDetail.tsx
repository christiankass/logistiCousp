"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type ReactNode } from "react";
import { Link, useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { parseNumber, procurementApi, type PurchaseOptions, type PurchaseRequestDetail as Detail } from "@/lib/procurement";
import { useSession, type SessionContext } from "../useSession";
import { ProcurementNav } from "./ProcurementNav";
import { PurchaseOrderBadge, PurchaseRequestBadge } from "./StatusBadges";

type Run = (action: () => Promise<Detail>) => Promise<boolean>;

/** Fiche d'une demande d'achat : lignes, validation, offres des fournisseurs et bon de commande. */
export function PurchaseRequestDetail({ id }: { id: number }) {
  const t = useTranslations("Procurement");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [options, setOptions] = useState<PurchaseOptions | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    procurementApi.request(ctx, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    procurementApi.options(ctx).then(setOptions).catch(() => setOptions(null));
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
      setNotice(t("detail.saved", { number: updated.number, status: t(`requestStatus.${updated.status}`) }));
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
  const money = (n: number | null, currency = d.currency) => (n === null ? "—" : format.number(n, { style: "currency", currency }));

  return (
    <>
      <ProcurementNav user={session.user} current={null} />
      <p>
        <Link href="/procurement">← {t("detail.back")}</Link>
      </p>
      <h1>
        {d.number} <PurchaseRequestBadge status={d.status} />
      </h1>
      {d.current_step && (
        <p className="muted">{t("detail.step", { order: d.current_step.order, count: d.current_step.count, role: d.current_step.role.name })}</p>
      )}

      <div className="card">
        <dl className="facts">
          <Fact label={t("detail.organization")}>{d.organization.code}</Fact>
          <Fact label={t("detail.department")}>{d.department?.name ?? "—"}</Fact>
          <Fact label={t("detail.createdBy")}>{d.created_by.full_name}</Fact>
          <Fact label={t("detail.estimated")}>{money(d.estimated_amount)}</Fact>
          {d.budget_line && <Fact label={t("detail.budgetLine")}>{d.budget_line}</Fact>}
          {d.origin_request && (
            <Fact label={t("detail.origin")}>
              <Link href={`/requests/${d.origin_request.id}`}>{d.origin_request.number}</Link>
            </Fact>
          )}
          {d.justification && <Fact label={t("detail.justification")}>{d.justification}</Fact>}
          {d.cancel_reason && <Fact label={t("detail.cancelReason")}>{d.cancel_reason}</Fact>}
        </dl>
        {d.requires_competition && <p className="muted small">{t("detail.competition", { min: d.min_quotations })}</p>}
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
              <th className="num">{t("detail.quantity")}</th>
              <th className="num">{t("detail.unitPrice")}</th>
              <th className="num">{t("detail.lineTotal")}</th>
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
                <td className="num">{format.number(i.quantity, "quantity")}</td>
                <td className="num">{money(i.estimated_unit_price)}</td>
                <td className="num">{i.estimated_unit_price === null ? "—" : money(i.quantity * i.estimated_unit_price)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      <Quotations detail={d} ctx={session} run={run} pending={pending} options={options} />

      {d.can.order && options && <OrderForm detail={d} ctx={session} options={options} />}

      {d.purchase_orders.length > 0 && (
        <>
          <h2>{t("detail.orders")}</h2>
          <ul>
            {d.purchase_orders.map((o) => (
              <li key={o.id}>
                <Link href={`/procurement/orders/${o.id}`}>
                  <strong>{o.number}</strong>
                </Link>{" "}
                <PurchaseOrderBadge status={o.status} /> · {o.supplier_name} · {money(o.total_amount, o.currency)}
              </li>
            ))}
          </ul>
        </>
      )}

      <h2>{t("detail.decisions")}</h2>
      {d.decisions.length === 0 ? (
        <p className="muted">{t("detail.noDecision")}</p>
      ) : (
        <ol className="history">
          {d.decisions.map((e, n) => (
            <li key={n}>
              <span className="muted small">{format.dateTime(new Date(e.at), "withTime")}</span>{" "}
              <strong>
                {t(`decision.${e.decision}`)} – {t("detail.stepN", { order: e.step.order, role: e.step.role.name })}
              </strong>{" "}
              <span className="muted">{t("detail.by", { name: e.by.full_name })}</span>
              {e.comment && (
                <div className="small">
                  <em>{e.comment}</em>
                </div>
              )}
            </li>
          ))}
        </ol>
      )}
    </>
  );
}

export function Fact({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div>
      <dt className="muted small">{label}</dt>
      <dd>{children}</dd>
    </div>
  );
}

type ActionProps = { detail: Detail; ctx: SessionContext; run: Run; pending: boolean };

function Actions({ detail: d, ctx, run, pending }: ActionProps) {
  const t = useTranslations("Procurement");
  const [comment, setComment] = useState("");
  const [reason, setReason] = useState("");
  if (!d.can.edit && !d.can.submit && !d.can.decide && !d.can.cancel) return null;
  const needsReason = comment.trim().length < 3;

  return (
    <section className="card actions-card">
      <h2>{t("actions.title")}</h2>
      {(d.can.edit || d.can.submit) && (
        <div className="actions">
          {d.can.edit && (
            <Link href={`/procurement/${d.id}/edit`} className="button-link secondary">
              {t("actions.edit")}
            </Link>
          )}
          {d.can.submit && (
            <button type="button" disabled={pending} onClick={() => run(() => procurementApi.submit(ctx, d.id))}>
              {t("actions.submit")}
            </button>
          )}
        </div>
      )}

      {d.can.decide && d.current_step && (
        <div className="form-grid">
          <p className="muted wide">{t("decide.intro", { order: d.current_step.order, count: d.current_step.count, role: d.current_step.role.name })}</p>
          <label className="wide">
            {t("decide.comment")}
            <input value={comment} onChange={(e) => setComment(e.target.value)} />
          </label>
          <div className="actions wide">
            <button type="button" disabled={pending} onClick={() => run(() => procurementApi.decide(ctx, d.id, "APPROUVE", comment.trim() || undefined))}>
              {t("decide.approve")}
            </button>
            <button type="button" className="secondary" disabled={pending || needsReason} onClick={() => run(() => procurementApi.decide(ctx, d.id, "RENVOYE", comment.trim()))}>
              {t("decide.return")}
            </button>
            <button type="button" className="secondary" disabled={pending || needsReason} onClick={() => run(() => procurementApi.decide(ctx, d.id, "REJETE", comment.trim()))}>
              {t("decide.reject")}
            </button>
          </div>
        </div>
      )}

      {d.can.cancel && (
        <form
          className="form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => procurementApi.cancelRequest(ctx, d.id, reason.trim()));
          }}
        >
          <label className="wide">
            {t("actions.cancelReason")}
            <input required minLength={3} value={reason} onChange={(e) => setReason(e.target.value)} />
          </label>
          <div className="actions wide">
            <button type="submit" className="secondary" disabled={pending || reason.trim().length < 3}>
              {t("actions.cancel")}
            </button>
          </div>
        </form>
      )}
    </section>
  );
}

/** Offres reçues (RG-30) : saisie, retrait, choix motivé d'une seule offre. */
function Quotations({ detail: d, ctx, run, pending, options }: ActionProps & { options: PurchaseOptions | null }) {
  const t = useTranslations("Procurement");
  const format = useFormatter();
  const [supplierId, setSupplierId] = useState<number | "">("");
  const [amount, setAmount] = useState("");
  const [days, setDays] = useState("");
  const [validUntil, setValidUntil] = useState("");
  const [choice, setChoice] = useState<{ id: number; reason: string } | null>(null);

  if (!d.can.quote && d.quotations.length === 0) return null;
  const quoted = new Set(d.quotations.map((q) => q.supplier.id));
  const suppliers = (options?.suppliers ?? []).filter((s) => !quoted.has(s.id));

  return (
    <>
      <h2>{t("quotes.title")}</h2>
      {d.quotations.length === 0 ? (
        <p className="muted">{t("quotes.none")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("quotes.supplier")}</th>
                <th className="num">{t("quotes.amount")}</th>
                <th className="num">{t("quotes.days")}</th>
                <th>{t("quotes.validUntil")}</th>
                <th>{t("quotes.choice")}</th>
              </tr>
            </thead>
            <tbody>
              {d.quotations.map((q) => (
                <tr key={q.id}>
                  <td>{q.supplier.name}</td>
                  <td className="num">{format.number(q.total_amount, { style: "currency", currency: q.currency })}</td>
                  <td className="num">{q.delivery_days ?? "—"}</td>
                  <td>{q.valid_until ? format.dateTime(new Date(`${q.valid_until}T00:00:00`), "short") : "—"}</td>
                  <td>
                    {q.is_selected ? (
                      <>
                        <span className="badge ok">{t("quotes.selected")}</span>
                        {q.selection_reason && <div className="muted small">{q.selection_reason}</div>}
                      </>
                    ) : (
                      d.can.quote && (
                        <span className="actions">
                          <button type="button" className="secondary small" disabled={pending} onClick={() => setChoice({ id: q.id, reason: "" })}>
                            {t("quotes.select")}
                          </button>
                          <button type="button" className="secondary small" disabled={pending} onClick={() => run(() => procurementApi.deleteQuotation(ctx, d.id, q.id))}>
                            {t("quotes.remove")}
                          </button>
                        </span>
                      )
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {choice && (
        <form
          className="card form-grid"
          onSubmit={async (e) => {
            e.preventDefault();
            if (await run(() => procurementApi.selectQuotation(ctx, d.id, choice.id, choice.reason.trim()))) setChoice(null);
          }}
        >
          <label className="wide">
            {t("quotes.reason")}
            <input required minLength={3} value={choice.reason} onChange={(e) => setChoice({ ...choice, reason: e.target.value })} />
          </label>
          <div className="actions wide">
            <button type="submit" disabled={pending || choice.reason.trim().length < 3}>
              {t("quotes.confirmSelect")}
            </button>
            <button type="button" className="secondary" onClick={() => setChoice(null)}>
              {t("quotes.cancel")}
            </button>
          </div>
        </form>
      )}

      {d.can.quote && (
        <form
          className="card form-grid"
          onSubmit={async (e) => {
            e.preventDefault();
            if (supplierId === "") return;
            const ok = await run(() =>
              procurementApi.addQuotation(ctx, d.id, {
                supplier_id: supplierId,
                total_amount: parseNumber(amount),
                delivery_days: days.trim() === "" ? undefined : Number(days),
                valid_until: validUntil || undefined,
              }),
            );
            if (ok) {
              setSupplierId("");
              setAmount("");
              setDays("");
              setValidUntil("");
            }
          }}
        >
          <h3 className="wide">{t("quotes.add")}</h3>
          <label>
            {t("quotes.supplier")}
            <select required value={supplierId} onChange={(e) => setSupplierId(e.target.value === "" ? "" : Number(e.target.value))}>
              <option value="">—</option>
              {suppliers.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name} ({s.code})
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("quotes.amount")} ({d.currency})
            <input required inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} />
          </label>
          <label>
            {t("quotes.days")}
            <input inputMode="numeric" value={days} onChange={(e) => setDays(e.target.value)} />
          </label>
          <label>
            {t("quotes.validUntil")}
            <input type="date" value={validUntil} onChange={(e) => setValidUntil(e.target.value)} />
          </label>
          <div className="actions wide">
            <button type="submit" disabled={pending || supplierId === "" || !(parseNumber(amount) >= 0) || amount.trim() === ""}>
              {t("quotes.save")}
            </button>
          </div>
        </form>
      )}
    </>
  );
}

/** Bon de commande issu de la demande : entrepôt de livraison, prix unitaires, fournisseur si aucune offre n'est retenue. */
function OrderForm({ detail: d, ctx, options }: { detail: Detail; ctx: SessionContext; options: PurchaseOptions }) {
  const t = useTranslations("Procurement");
  const router = useRouter();
  const selected = d.quotations.find((q) => q.is_selected);
  const warehouses = options.warehouses.filter((w) => w.organization_id === d.organization.id);
  const [warehouseId, setWarehouseId] = useState<number | "">(warehouses.length === 1 ? warehouses[0].id : "");
  const [supplierId, setSupplierId] = useState<number | "">("");
  const [expected, setExpected] = useState("");
  const [prices, setPrices] = useState<Record<number, string>>(
    Object.fromEntries(d.items.map((i) => [i.id, i.estimated_unit_price === null ? "" : String(i.estimated_unit_price)])),
  );
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);
  const blocked = !selected && (d.requires_competition || d.quotations.length > 0);

  return (
    <form
      className="card form-grid"
      onSubmit={async (e) => {
        e.preventDefault();
        if (warehouseId === "") return;
        setPending(true);
        setError(null);
        try {
          const po = await procurementApi.createOrder(ctx, {
            purchase_request_id: d.id,
            supplier_id: selected ? undefined : supplierId === "" ? undefined : supplierId,
            delivery_warehouse_id: warehouseId,
            expected_date: expected || undefined,
            lines: d.items.map((i) => ({ purchase_request_item_id: i.id, unit_price: parseNumber(prices[i.id] ?? "") })),
          });
          router.push(`/procurement/orders/${po.id}`);
        } catch (err) {
          setError(err instanceof ApiError ? err.userMessage : t("networkError"));
          setPending(false);
        }
      }}
    >
      <h2 className="wide">{t("order.title")}</h2>
      {blocked ? (
        <p className="muted wide">{t("order.selectFirst", { min: d.min_quotations || 1 })}</p>
      ) : (
        <>
          <p className="muted wide">{selected ? t("order.withQuote", { supplier: selected.supplier.name }) : t("order.direct")}</p>
          {!selected && (
            <label>
              {t("quotes.supplier")}
              <select required value={supplierId} onChange={(e) => setSupplierId(e.target.value === "" ? "" : Number(e.target.value))}>
                <option value="">—</option>
                {options.suppliers.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.name} ({s.code})
                  </option>
                ))}
              </select>
            </label>
          )}
          <label>
            {t("order.warehouse")}
            <select required value={warehouseId} onChange={(e) => setWarehouseId(e.target.value === "" ? "" : Number(e.target.value))}>
              <option value="">—</option>
              {warehouses.map((w) => (
                <option key={w.id} value={w.id}>
                  {w.code} – {w.name}
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("order.expected")}
            <input type="date" value={expected} onChange={(e) => setExpected(e.target.value)} />
          </label>
          {d.items.map((i) => (
            <label key={i.id}>
              {t("order.priceFor", { product: i.product.code })}
              <input required inputMode="decimal" value={prices[i.id] ?? ""} onChange={(e) => setPrices((p) => ({ ...p, [i.id]: e.target.value }))} />
            </label>
          ))}
          {error && <p role="alert" className="form-error wide">{error}</p>}
          <div className="actions wide">
            <button type="submit" disabled={pending || warehouseId === "" || (!selected && supplierId === "")}>
              {t("order.create")}
            </button>
          </div>
        </>
      )}
    </form>
  );
}
