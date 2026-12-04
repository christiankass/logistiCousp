"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { emergencyApi, type EmergencyOptions, type Need, type OperationDetail as Detail, type OperationStatus, type TeamRole } from "@/lib/emergency";
import { parseNumber } from "@/lib/procurement";
import { Alerts, Badge, Fact, toDate } from "../common/ui";
import { useSession, type SessionContext } from "../useSession";
import { EmergencyNav, OperationBadge, ShipmentBadge } from "./EmergencyNav";

type Act = (action: () => Promise<string>) => Promise<boolean>;

/** Fiche d'une opération : besoins et couverture, préemption (RG-50), mobilisation, équipes, ressources (RG-51). */
export function OperationDetail({ id }: { id: number }) {
  const t = useTranslations("Emergency");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [options, setOptions] = useState<EmergencyOptions | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    const fail = (e: unknown) => setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    emergencyApi.get(ctx, id).then(setDetail).catch(fail);
    emergencyApi.options(ctx).then(setOptions).catch(fail);
  }, [ctx, id, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  const act: Act = async (action) => {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      const message = await action();
      setDetail(await emergencyApi.get(session, id));
      setNotice(message);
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
        <EmergencyNav user={session.user} current={null} />
        {error ? <Alerts error={error} /> : <p className="muted">{t("loading")}</p>}
      </>
    );
  }
  const d = detail;
  const date = (v: string) => format.dateTime(toDate(v), "short");
  const qty = (v: number) => format.number(v, "quantity");

  return (
    <>
      <EmergencyNav user={session.user} current={null} />
      <p>
        <Link href="/emergencies">← {t("detail.back")}</Link>
      </p>
      <h1>
        {d.code} <OperationBadge status={d.status} />
      </h1>
      <p className="muted">{d.name}</p>
      <div className="card">
        <dl className="facts">
          <Fact label={t("detail.hazard")}>{t(`hazard.${d.hazard}`)}</Fact>
          <Fact label={t("detail.province")}>{d.province.name}</Fact>
          <Fact label={t("detail.coordinator")}>{d.coordinator.full_name}</Fact>
          <Fact label={t("detail.started")}>{format.dateTime(new Date(d.started_at), "short")}</Fact>
          {d.ended_at && <Fact label={t("detail.ended")}>{format.dateTime(new Date(d.ended_at), "short")}</Fact>}
          {d.zone_description && <Fact label={t("detail.zone")}>{d.zone_description}</Fact>}
          {d.closing_notes && <Fact label={t("detail.closingNotes")}>{d.closing_notes}</Fact>}
        </dl>
        <p className="actions">
          <Link href={`/emergencies/${d.id}/report`} className="button-link secondary">
            {t("detail.report")}
          </Link>
        </p>
      </div>
      <Alerts notice={notice} error={error} />
      {d.next_statuses.length > 0 && <PhaseCard detail={d} ctx={session} act={act} pending={pending} />}

      <h2>{t("needs.title")}</h2>
      <p className="muted small">{t("needs.intro")}</p>
      {d.needs.length === 0 ? (
        <p className="muted">{t("needs.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("needs.product")}</th>
                <th className="num">{t("needs.needed")}</th>
                <th className="num">{t("needs.approved")}</th>
                <th className="num">{t("needs.shipped")}</th>
                <th className="num">{t("needs.held")}</th>
                <th>{t("needs.coverage")}</th>
                <th>{t("needs.stock")}</th>
                {d.can.contribute && <th />}
              </tr>
            </thead>
            <tbody>
              {d.needs.map((n) => (
                <tr key={n.id}>
                  <td>
                    {n.product.code}
                    <div className="muted small">{n.product.name}</div>
                  </td>
                  <td className="num">{qty(n.qty_needed)} {n.product.unit_code}</td>
                  <td className="num">{qty(n.qty_approved)}</td>
                  <td className="num">{qty(n.qty_shipped)}</td>
                  <td className="num">{n.qty_held > 0 ? qty(n.qty_held) : "—"}</td>
                  <td>
                    <Coverage value={n.coverage} />
                  </td>
                  <td className="small">
                    {n.stock.length === 0
                      ? "—"
                      : n.stock.map((s) => (
                          <div key={s.warehouse_id}>
                            {t("needs.stockLine", { warehouse: s.warehouse_code, available: qty(s.available) })}
                            {s.preemptable > 0 && <span className="muted"> · {t("needs.preemptable", { qty: qty(s.preemptable) })}</span>}
                          </div>
                        ))}
                  </td>
                  {d.can.contribute && (
                    <td>
                      <button type="button" className="secondary small" disabled={pending}
                        onClick={() => void act(async () => {
                          await emergencyApi.deleteNeed(session, d.id, n.id);
                          return t("needs.deleted", { product: n.product.code });
                        })}
                      >
                        {t("needs.delete")}
                      </button>
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {d.can.contribute && options && <NeedForm detail={d} options={options} ctx={session} act={act} pending={pending} />}
      {d.can.preempt && d.needs.length > 0 && <PreemptForm detail={d} ctx={session} act={act} pending={pending} />}
      {d.holds.length > 0 && (
        <>
          <h3>{t("holds.title")}</h3>
          <ul className="history">
            {d.holds.map((h) => (
              <li key={`${h.warehouse_code}-${h.product_code}`}>
                {t("holds.line", { qty: qty(h.quantity), unit: h.unit_code, product: h.product_name, warehouse: h.warehouse_code })}
                <span className="muted small"> · {t("holds.until", { date: format.dateTime(new Date(h.expires_at), "withTime") })}</span>
              </li>
            ))}
          </ul>
        </>
      )}

      {d.can.mobilize && options && <MobilizeForm detail={d} options={options} ctx={session} act={act} pending={pending} />}

      <div className="grid">
        <section className="card">
          <h2>{t("resources.requests")}</h2>
          {d.requests.length === 0 ? (
            <p className="muted">{t("resources.none")}</p>
          ) : (
            <ul className="history">
              {d.requests.map((r) => (
                <li key={r.id}>
                  <Link href={`/requests/${r.id}`}>{r.number}</Link> <Badge>{t(`requestStatus.${r.status}`)}</Badge>
                  <div className="muted small">{r.requester} → {r.destination}</div>
                </li>
              ))}
            </ul>
          )}
        </section>
        <section className="card">
          <h2>{t("resources.missions")}</h2>
          {d.missions.length === 0 ? (
            <p className="muted">{t("resources.none")}</p>
          ) : (
            <ul className="history">
              {d.missions.map((m) => (
                <li key={m.id}>
                  <Link href={`/fleet/missions/${m.id}`}>{m.number}</Link> · {m.destination}
                  <div className="muted small">{[m.plate_number, m.distance_km !== null && `${format.number(m.distance_km)} km`].filter(Boolean).join(" · ")}</div>
                </li>
              ))}
            </ul>
          )}
        </section>
        <section className="card">
          <h2>{t("resources.shipments")}</h2>
          {d.shipments.length === 0 ? (
            <p className="muted">{t("resources.none")}</p>
          ) : (
            <ul className="history">
              {d.shipments.map((s) => (
                <li key={s.id}>
                  <Link href={`/shipments/${s.id}`}>{s.number}</Link> <ShipmentBadge status={s.status} />
                  <div className="muted small">{s.request_number}{s.carrier && ` · ${s.carrier}`}</div>
                </li>
              ))}
            </ul>
          )}
          {d.can.ship && (
            <p>
              <Link href="/shipments" className="button-link secondary">{t("resources.newShipment")}</Link>
            </p>
          )}
        </section>
      </div>

      <h2>{t("team.title")}</h2>
      {d.team.length === 0 ? (
        <p className="muted">{t("team.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("team.member")}</th>
                <th>{t("team.role")}</th>
                <th>{t("team.period")}</th>
                {d.can.contribute && <th />}
              </tr>
            </thead>
            <tbody>
              {d.team.map((m) => (
                <tr key={`${m.user_id}-${m.deployed_from}`}>
                  <td>
                    {m.full_name} {m.active && <Badge tone="ok">{t("team.deployed")}</Badge>}
                  </td>
                  <td>{t(`teamRole.${m.team_role}`)}</td>
                  <td>{m.deployed_to ? t("team.range", { from: date(m.deployed_from), to: date(m.deployed_to) }) : t("team.since", { from: date(m.deployed_from) })}</td>
                  {d.can.contribute && (
                    <td>
                      {m.active && (
                        <button type="button" className="secondary small" disabled={pending}
                          onClick={() => void act(async () => {
                            await emergencyApi.release(session, d.id, { user_id: m.user_id, deployed_from: m.deployed_from, deployed_to: new Date().toISOString().slice(0, 10) });
                            return t("team.released", { name: m.full_name });
                          })}
                        >
                          {t("team.release")}
                        </button>
                      )}
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {d.can.contribute && options && <DeployForm detail={d} options={options} ctx={session} act={act} pending={pending} />}
    </>
  );
}

function Coverage({ value }: { value: number | null }) {
  const format = useFormatter();
  if (value === null) return <>—</>;
  const tone = value >= 1 ? "ok" : value >= 0.5 ? "warn" : "danger";
  return (
    <span className="coverage">
      <meter min={0} max={1} low={0.5} high={0.99} optimum={1} value={value} />
      <Badge tone={tone}>{format.number(value, { style: "percent" })}</Badge>
    </span>
  );
}

function PhaseCard({ detail: d, ctx, act, pending }: { detail: Detail; ctx: SessionContext; act: Act; pending: boolean }) {
  const t = useTranslations("Emergency");
  const [notes, setNotes] = useState("");
  const move = (to: OperationStatus) => act(async () => {
    await emergencyApi.transition(ctx, d.id, to, to === "CLOTUREE" ? notes.trim() : undefined);
    return t("phase.done", { status: t(`status.${to}`) });
  });
  return (
    <section className="card actions-card">
      <h2>{t("phase.title")}</h2>
      <div className="actions">
        {d.next_statuses.filter((s) => s !== "CLOTUREE").map((s) => (
          <button key={s} type="button" className="secondary" disabled={pending} onClick={() => void move(s)}>
            {t(`phase.to.${s}`)}
          </button>
        ))}
      </div>
      {d.next_statuses.includes("CLOTUREE") && (
        <form className="form-grid" onSubmit={(e) => { e.preventDefault(); void move("CLOTUREE"); }}>
          <label className="wide">
            {t("phase.closingNotes")}
            <textarea required minLength={10} rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} placeholder={t("phase.closingPlaceholder")} />
          </label>
          <div className="wide">
            <button type="submit" className="danger" disabled={pending || notes.trim().length < 10}>{t("phase.close")}</button>
          </div>
        </form>
      )}
    </section>
  );
}

function NeedForm({ detail: d, options, ctx, act, pending }: { detail: Detail; options: EmergencyOptions; ctx: SessionContext; act: Act; pending: boolean }) {
  const t = useTranslations("Emergency.needs");
  const [product, setProduct] = useState("");
  const [quantity, setQuantity] = useState("");
  return (
    <form
      className="card form-grid"
      onSubmit={(e) => {
        e.preventDefault();
        const p = options.products.find((x) => x.id === Number(product));
        void act(async () => {
          await emergencyApi.saveNeed(ctx, d.id, Number(product), parseNumber(quantity));
          return t("saved", { product: p?.code ?? "" });
        }).then((ok) => ok && (setProduct(""), setQuantity("")));
      }}
    >
      <h3 className="wide">{t("add")}</h3>
      <label>
        {t("product")}
        <select required value={product} onChange={(e) => setProduct(e.target.value)}>
          <option value="">{t("choose")}</option>
          {options.products.map((p) => (
            <option key={p.id} value={p.id}>
              {p.code} · {p.name}
            </option>
          ))}
        </select>
      </label>
      <label>
        {t("needed")}
        <input required inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} />
      </label>
      <p className="wide muted small">{t("addHint")}</p>
      <div className="wide">
        <button type="submit" disabled={pending}>{t("submit")}</button>
      </div>
    </form>
  );
}

function PreemptForm({ detail: d, ctx, act, pending }: { detail: Detail; ctx: SessionContext; act: Act; pending: boolean }) {
  const t = useTranslations("Emergency.preempt");
  const format = useFormatter();
  const [need, setNeed] = useState(String(d.needs[0].id));
  const chosen: Need | undefined = d.needs.find((n) => n.id === Number(need));
  const [warehouse, setWarehouse] = useState(chosen?.stock[0] ? String(chosen.stock[0].warehouse_id) : "");
  const [quantity, setQuantity] = useState("");
  const stock = chosen?.stock.find((s) => s.warehouse_id === Number(warehouse));
  return (
    <form
      className="card form-grid"
      onSubmit={(e) => {
        e.preventDefault();
        if (!chosen) return;
        void act(async () => {
          const r = await emergencyApi.preempt(ctx, d.id, { warehouse_id: Number(warehouse), product_id: chosen.product.id, quantity: parseNumber(quantity) });
          const held = format.number(Number(r.held), "quantity");
          return r.released_requests.length > 0
            ? t("doneWithRequests", { held, unit: chosen.product.unit_code, requests: r.released_requests.join(", ") })
            : t("done", { held, unit: chosen.product.unit_code });
        }).then((ok) => ok && setQuantity(""));
      }}
    >
      <h3 className="wide">{t("title")}</h3>
      <p className="wide muted small">{t("intro")}</p>
      <label>
        {t("product")}
        <select value={need} onChange={(e) => {
          setNeed(e.target.value);
          const n = d.needs.find((x) => x.id === Number(e.target.value));
          setWarehouse(n?.stock[0] ? String(n.stock[0].warehouse_id) : "");
        }}>
          {d.needs.map((n) => (
            <option key={n.id} value={n.id}>
              {n.product.code} · {n.product.name}
            </option>
          ))}
        </select>
      </label>
      <label>
        {t("warehouse")}
        <select required value={warehouse} onChange={(e) => setWarehouse(e.target.value)}>
          {chosen?.stock.map((s) => (
            <option key={s.warehouse_id} value={s.warehouse_id}>
              {s.warehouse_code}
            </option>
          ))}
        </select>
      </label>
      <label>
        {t("quantity")}
        <input required inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} />
      </label>
      {stock && (
        <p className="wide small">
          {t("capacity", { available: format.number(stock.available, "quantity"), preemptable: format.number(stock.preemptable, "quantity"), unit: chosen?.product.unit_code ?? "" })}
        </p>
      )}
      <div className="wide">
        <button type="submit" className="danger" disabled={pending || !warehouse}>{t("submit")}</button>
      </div>
    </form>
  );
}

function MobilizeForm({ detail: d, options, ctx, act, pending }: { detail: Detail; options: EmergencyOptions; ctx: SessionContext; act: Act; pending: boolean }) {
  const t = useTranslations("Emergency.mobilize");
  const format = useFormatter();
  const departments = options.departments.filter((x) => x.organization_id === d.organization.id);
  const warehouses = options.warehouses.filter((x) => x.organization_id === d.organization.id);
  const [department, setDepartment] = useState(departments[0] ? String(departments[0].id) : "");
  const [warehouse, setWarehouse] = useState(warehouses[0] ? String(warehouses[0].id) : "");
  const [justification, setJustification] = useState("");
  // Proposition : reste à couvrir de chaque besoin (besoin − déjà demandé).
  const remaining = (n: Need) => Math.max(0, n.qty_needed - n.qty_requested);
  const [lines, setLines] = useState<Record<number, string>>(() =>
    Object.fromEntries(d.needs.map((n) => [n.product.id, remaining(n) > 0 ? String(remaining(n)) : ""])),
  );
  const items = d.needs.map((n) => ({ product_id: n.product.id, qty_requested: lines[n.product.id] ? parseNumber(lines[n.product.id]) : 0 })).filter((i) => i.qty_requested > 0);

  return (
    <form
      className="card form-grid"
      onSubmit={(e) => {
        e.preventDefault();
        void act(async () => {
          const r = await emergencyApi.mobilize(ctx, d.id, {
            department_id: Number(department), preferred_warehouse_id: warehouse ? Number(warehouse) : undefined,
            justification: justification.trim() || undefined, allow_partial: true, items,
          });
          return t("done", { number: r.number });
        });
      }}
    >
      <h2 className="wide">{t("title")}</h2>
      <p className="wide muted small">{t("intro")}</p>
      <label>
        {t("department")}
        <select required value={department} onChange={(e) => setDepartment(e.target.value)}>
          {departments.map((x) => (
            <option key={x.id} value={x.id}>
              {x.code} – {x.name}
            </option>
          ))}
        </select>
      </label>
      <label>
        {t("warehouse")}
        <select value={warehouse} onChange={(e) => setWarehouse(e.target.value)}>
          {warehouses.map((x) => (
            <option key={x.id} value={x.id}>
              {x.code} – {x.name}
            </option>
          ))}
        </select>
      </label>
      <label className="wide">
        {t("justification")}
        <input maxLength={2000} value={justification} onChange={(e) => setJustification(e.target.value)} placeholder={t("justificationPlaceholder")} />
      </label>
      {d.needs.length === 0 ? (
        <p className="wide muted">{t("noNeeds")}</p>
      ) : (
        <fieldset className="wide line">
          <legend>{t("items")}</legend>
          {d.needs.map((n) => (
            <label key={n.id}>
              {n.product.code}
              <input inputMode="decimal" value={lines[n.product.id] ?? ""} onChange={(e) => setLines((l) => ({ ...l, [n.product.id]: e.target.value }))} />
              <span className="muted small">{t("remaining", { qty: format.number(remaining(n), "quantity"), unit: n.product.unit_code })}</span>
            </label>
          ))}
        </fieldset>
      )}
      <div className="wide">
        <button type="submit" disabled={pending || items.length === 0 || !department}>{t("submit")}</button>
      </div>
    </form>
  );
}

function DeployForm({ detail: d, options, ctx, act, pending }: { detail: Detail; options: EmergencyOptions; ctx: SessionContext; act: Act; pending: boolean }) {
  const t = useTranslations("Emergency");
  const users = options.users.filter((u) => u.organization_id === d.organization.id);
  const [form, setForm] = useState({ user: "", role: "", from: new Date().toISOString().slice(0, 10), to: "" });
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }));
  return (
    <form
      className="card form-grid"
      onSubmit={(e) => {
        e.preventDefault();
        const name = users.find((u) => u.id === Number(form.user))?.full_name ?? "";
        void act(async () => {
          await emergencyApi.deploy(ctx, d.id, { user_id: Number(form.user), team_role: form.role as TeamRole, deployed_from: form.from, deployed_to: form.to || null });
          return t("team.saved", { name });
        }).then((ok) => ok && setForm((f) => ({ ...f, user: "", role: "" })));
      }}
    >
      <h3 className="wide">{t("team.add")}</h3>
      <label>
        {t("team.member")}
        <select required value={form.user} onChange={set("user")}>
          <option value="">{t("needs.choose")}</option>
          {users.map((u) => (
            <option key={u.id} value={u.id}>
              {u.full_name}
            </option>
          ))}
        </select>
      </label>
      <label>
        {t("team.role")}
        <select required value={form.role} onChange={set("role")}>
          <option value="">{t("needs.choose")}</option>
          {options.team_roles.map((r) => (
            <option key={r} value={r}>
              {t(`teamRole.${r}`)}
            </option>
          ))}
        </select>
      </label>
      <label>
        {t("team.from")}
        <input type="date" required value={form.from} onChange={set("from")} />
      </label>
      <label>
        {t("team.to")}
        <input type="date" value={form.to} onChange={set("to")} />
      </label>
      <div className="wide">
        <button type="submit" disabled={pending}>{t("team.submit")}</button>
      </div>
    </form>
  );
}
