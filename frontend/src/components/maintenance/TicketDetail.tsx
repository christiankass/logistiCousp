"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { maintenanceApi, type TicketDetail as Detail } from "@/lib/maintenance";
import { parseNumber } from "@/lib/procurement";
import { stockApi, type Balance } from "@/lib/stock";
import { Alerts, Fact } from "../common/ui";
import { useSession, type SessionContext } from "../useSession";
import { MaintenanceNav, PriorityBadge, TicketBadge } from "./MaintenanceNav";

type Run = (action: () => Promise<Detail>) => Promise<boolean>;

/** Fiche ticket : affectation, travaux, pièces, résolution et validation (RG-45, RG-02). */
export function TicketDetail({ id }: { id: number }) {
  const t = useTranslations("Maintenance");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    maintenanceApi.ticket(ctx, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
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
      setNotice(t("detail.saved", { number: updated.number, status: t(`status.${updated.status}`) }));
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
        <MaintenanceNav user={session.user} current={null} />
        {error ? <Alerts error={error} /> : <p className="muted">{t("loading")}</p>}
      </>
    );
  }
  const d = detail;
  const when = (v: string | null) => (v ? format.dateTime(new Date(v), "withTime") : "—");
  const money = (v: number) => format.number(v, { style: "currency", currency: d.currency });
  const targetHref = d.target.kind === "ASSET" ? `/assets/${d.target.id}` : `/fleet/vehicles/${d.target.id}`;

  return (
    <>
      <MaintenanceNav user={session.user} current={null} />
      <p>
        <Link href="/maintenance">← {t("detail.back")}</Link>
      </p>
      <h1>
        {d.number} <TicketBadge status={d.status} /> <PriorityBadge priority={d.priority} />
      </h1>
      <div className="grid">
        <section className="card">
          <h2>{t("detail.problem")}</h2>
          <p>{d.description}</p>
          <dl className="facts">
            <Fact label={t(`kind.${d.target.kind}`)}>
              <Link href={targetHref}>{d.target.code}</Link> · {d.target.label}
            </Fact>
            <Fact label={t("detail.targetStatus")}>{d.target.status ? t(`targetStatus.${d.target.status}`) : "—"}</Fact>
            <Fact label={t("detail.site")}>{d.site.code} – {d.site.name}</Fact>
            <Fact label={t("detail.type")}>{t(`type.${d.ticket_type}`)}{d.plan && ` · ${d.plan.name}`}</Fact>
            <Fact label={t("detail.reportedBy")}>{d.reported_by.full_name} · {when(d.created_at)}</Fact>
            {d.previous_status && <Fact label={t("detail.previousStatus")}>{t(`targetStatus.${d.previous_status}`)}</Fact>}
          </dl>
        </section>
        <section className="card">
          <h2>{t("detail.work")}</h2>
          <dl className="facts">
            <Fact label={t("detail.technician")}>{d.technician?.full_name ?? d.external_provider ?? "—"}</Fact>
            {d.scheduled_for && <Fact label={t("detail.scheduled")}>{when(d.scheduled_for)}</Fact>}
            {d.resolution_notes && <Fact label={t("detail.resolution")}>{d.resolution_notes}</Fact>}
            {d.resolved_by && <Fact label={t("detail.resolvedBy")}>{d.resolved_by.full_name} · {when(d.resolved_at)}</Fact>}
            {d.validated_by && <Fact label={t("detail.validatedBy")}>{d.validated_by.full_name}</Fact>}
            {d.status_reason && <Fact label={t("detail.reason")}>{d.status_reason}</Fact>}
            <Fact label={t("detail.cost")}>
              {t("detail.costBreakdown", { parts: money(d.parts_cost), labor: money(d.labor_cost), total: money(d.total_cost) })}
            </Fact>
          </dl>
        </section>
      </div>
      <Alerts notice={notice} error={error} />
      {d.validation_blocked && <p className="form-error">{t("detail.validationBlocked")}</p>}
      <Actions detail={d} ctx={session} run={run} pending={pending} />
      <h2>{t("parts.title")}</h2>
      {d.parts.length === 0 ? (
        <p className="muted">{t("parts.none")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("parts.description")}</th>
                <th>{t("parts.source")}</th>
                <th className="num">{t("parts.quantity")}</th>
                <th className="num">{t("parts.unitCost")}</th>
                <th className="num">{t("parts.total")}</th>
              </tr>
            </thead>
            <tbody>
              {d.parts.map((p) => (
                <tr key={p.id}>
                  <td>{p.description}</td>
                  <td>
                    {t(`parts.${p.source}`)}
                    {p.warehouse_code && <div className="muted small">{[p.warehouse_code, p.lot_number].filter(Boolean).join(" · ")}</div>}
                  </td>
                  <td className="num">{format.number(p.quantity, "quantity")}</td>
                  <td className="num">{p.unit_cost === null ? "—" : money(p.unit_cost)}</td>
                  <td className="num">{p.total === null ? "—" : money(p.total)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {d.can.add_part && <PartForm detail={d} ctx={session} run={run} pending={pending} />}
    </>
  );
}

function Actions({ detail: d, ctx, run, pending }: { detail: Detail; ctx: SessionContext; run: Run; pending: boolean }) {
  const t = useTranslations("Maintenance");
  const [technician, setTechnician] = useState(d.technician ? String(d.technician.id) : "");
  const [provider, setProvider] = useState(d.external_provider ?? "");
  const [scheduled, setScheduled] = useState("");
  const [notes, setNotes] = useState("");
  const [labor, setLabor] = useState("");
  const [comment, setComment] = useState("");
  const [reason, setReason] = useState("");
  const c = d.can;
  if (!c.assign && !c.cancel && !c.start && !c.hold && !c.resume && !c.resolve && !c.validate) return null;

  return (
    <section className="card actions-card">
      <h2>{t("actions.title")}</h2>
      {c.assign && d.technicians && (
        <form
          className="form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => maintenanceApi.assign(ctx, d.id, {
              technician_id: technician ? Number(technician) : null,
              external_provider: provider.trim() || null,
              scheduled_for: scheduled ? new Date(scheduled).toISOString() : null,
            }));
          }}
        >
          <h3 className="wide">{d.status === "AFFECTE" ? t("actions.reassign") : t("actions.assign")}</h3>
          <label>
            {t("actions.technician")}
            <select value={technician} onChange={(e) => setTechnician(e.target.value)}>
              <option value="">{t("actions.noTechnician")}</option>
              {d.technicians.map((u) => (
                <option key={u.id} value={u.id}>
                  {u.full_name} ({t("actions.load", { count: u.open_tickets })})
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("actions.provider")}
            <input value={provider} onChange={(e) => setProvider(e.target.value)} maxLength={200} placeholder={t("actions.providerPlaceholder")} />
          </label>
          <label>
            {t("actions.scheduled")}
            <input type="datetime-local" value={scheduled} onChange={(e) => setScheduled(e.target.value)} />
          </label>
          <div className="wide">
            <button type="submit" disabled={pending || (!technician && !provider.trim())}>{t("actions.assignSubmit")}</button>
          </div>
        </form>
      )}
      {(c.start || c.hold || c.resume) && <div className="actions">
        {c.start && (
          <button type="button" disabled={pending} onClick={() => void run(() => maintenanceApi.step(ctx, d.id, "start"))}>
            {t("actions.start")}
          </button>
        )}
        {c.hold && (
          <button type="button" className="secondary" disabled={pending} onClick={() => void run(() => maintenanceApi.step(ctx, d.id, "hold"))}>
            {t("actions.hold")}
          </button>
        )}
        {c.resume && (
          <button type="button" disabled={pending} onClick={() => void run(() => maintenanceApi.step(ctx, d.id, "resume"))}>
            {t("actions.resume")}
          </button>
        )}
      </div>}
      {c.resolve && (
        <form
          className="form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => maintenanceApi.resolve(ctx, d.id, { resolution_notes: notes.trim(), labor_cost: labor.trim() ? parseNumber(labor) : null }));
          }}
        >
          <h3 className="wide">{t("actions.resolve")}</h3>
          <label className="wide">
            {t("actions.notes")}
            <textarea required minLength={3} rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} placeholder={t("actions.notesPlaceholder")} />
          </label>
          <label>
            {t("actions.labor", { currency: d.currency })}
            <input inputMode="decimal" value={labor} onChange={(e) => setLabor(e.target.value)} />
          </label>
          <div className="wide">
            <button type="submit" disabled={pending}>{t("actions.resolveSubmit")}</button>
          </div>
        </form>
      )}
      {c.validate && (
        <form className="form-grid" onSubmit={(e) => e.preventDefault()}>
          <h3 className="wide">{t("actions.validate")}</h3>
          <p className="wide muted small">{t("actions.validateIntro")}</p>
          <label className="wide">
            {t("actions.comment")}
            <input value={comment} onChange={(e) => setComment(e.target.value)} maxLength={1000} placeholder={t("actions.commentPlaceholder")} />
          </label>
          <div className="wide actions">
            <button type="button" disabled={pending} onClick={() => void run(() => maintenanceApi.validate(ctx, d.id, "APPROUVE", comment.trim() || undefined))}>
              {t("actions.approve")}
            </button>
            <button type="button" className="danger" disabled={pending || comment.trim().length < 3} onClick={() => void run(() => maintenanceApi.validate(ctx, d.id, "REJETE", comment.trim()))}>
              {t("actions.reject")}
            </button>
          </div>
        </form>
      )}
      {c.cancel && (
        <form
          className="form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => maintenanceApi.cancel(ctx, d.id, reason.trim()));
          }}
        >
          <h3 className="wide">{t("actions.cancel")}</h3>
          <label className="wide">
            {t("actions.reason")}
            <input required minLength={3} value={reason} onChange={(e) => setReason(e.target.value)} />
          </label>
          <div className="wide">
            <button type="submit" className="danger" disabled={pending}>{t("actions.cancelSubmit")}</button>
          </div>
        </form>
      )}
    </section>
  );
}

/** Pièce utilisée : sortie du stock (FEFO) ou achat externe. */
function PartForm({ detail: d, ctx, run, pending }: { detail: Detail; ctx: SessionContext; run: Run; pending: boolean }) {
  const t = useTranslations("Maintenance.parts");
  const format = useFormatter();
  const fromStock = (d.warehouses?.length ?? 0) > 0;
  const [source, setSource] = useState<"STOCK" | "EXTERNE">(fromStock ? "STOCK" : "EXTERNE");
  const [warehouse, setWarehouse] = useState(d.warehouses?.[0] ? String(d.warehouses[0].id) : "");
  const [balances, setBalances] = useState<Balance[]>([]);
  const [product, setProduct] = useState("");
  const [description, setDescription] = useState("");
  const [quantity, setQuantity] = useState("1");
  const [cost, setCost] = useState("");

  useEffect(() => {
    if (source !== "STOCK" || !warehouse) return;
    stockApi.balances(ctx, { warehouse_id: Number(warehouse), by: "product", only_in_stock: true }).then(setBalances).catch(() => setBalances([]));
  }, [ctx, source, warehouse]);

  return (
    <form
      className="card form-grid"
      onSubmit={(e) => {
        e.preventDefault();
        const qty = parseNumber(quantity);
        void run(() => maintenanceApi.addPart(ctx, d.id, source === "STOCK"
          ? { warehouse_id: Number(warehouse), product_id: Number(product), quantity: qty }
          : { description: description.trim(), quantity: qty, unit_cost: cost.trim() ? parseNumber(cost) : null },
        )).then((ok) => {
          if (ok) {
            setProduct("");
            setDescription("");
            setQuantity("1");
            setCost("");
          }
        });
      }}
    >
      <h3 className="wide">{t("add")}</h3>
      {fromStock && (
        <fieldset className="checks">
          <legend>{t("source")}</legend>
          {(["STOCK", "EXTERNE"] as const).map((s) => (
            <label key={s} className="checkbox">
              <input type="radio" name="source" checked={source === s} onChange={() => setSource(s)} /> {t(s)}
            </label>
          ))}
        </fieldset>
      )}
      {source === "STOCK" ? (
        <>
          <label>
            {t("warehouse")}
            <select value={warehouse} onChange={(e) => setWarehouse(e.target.value)}>
              {d.warehouses?.map((w) => (
                <option key={w.id} value={w.id}>
                  {w.code} – {w.name}
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("product")}
            <select required value={product} onChange={(e) => setProduct(e.target.value)}>
              <option value="">{t("choose")}</option>
              {balances.map((b) => (
                <option key={b.product.id} value={b.product.id}>
                  {b.product.code} · {b.product.name} ({t("available", { qty: format.number(b.qty_available, "quantity"), unit: b.product.unit_code })})
                </option>
              ))}
            </select>
          </label>
        </>
      ) : (
        <>
          <label>
            {t("description")}
            <input required minLength={2} maxLength={200} value={description} onChange={(e) => setDescription(e.target.value)} />
          </label>
          <label>
            {t("unitCost")} ({d.currency})
            <input inputMode="decimal" value={cost} onChange={(e) => setCost(e.target.value)} />
          </label>
        </>
      )}
      <label>
        {t("quantity")}
        <input required inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} />
      </label>
      <p className="wide muted small">{source === "STOCK" ? t("stockHint") : t("externalHint")}</p>
      <div className="wide">
        <button type="submit" disabled={pending}>{t("submit")}</button>
      </div>
    </form>
  );
}
