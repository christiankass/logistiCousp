"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import type { AssetCondition } from "@/lib/assets";
import { ApiError } from "@/lib/auth";
import { itApi, type EquipmentDetail as Detail, type ItOptions } from "@/lib/it";
import { AssetBadge } from "../assets/AssetNav";
import { QrCode } from "../assets/QrLabel";
import { Alerts, Badge, Fact, toDate } from "../common/ui";
import { useSession, type SessionContext } from "../useSession";
import { CriticalityBadge, ItNav } from "./ItNav";

type Run = (action: () => Promise<Detail>, message?: (d: Detail) => string) => Promise<boolean>;

/** Fiche d'un matériel informatique : technique, attribution, licences installées, contrats, pannes. */
export function EquipmentDetail({ id }: { id: number }) {
  const t = useTranslations("It");
  const ta = useTranslations("Assets");
  const tm = useTranslations("Maintenance");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [options, setOptions] = useState<ItOptions | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    itApi.getEquipment(ctx, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    itApi.options(ctx).then(setOptions).catch(() => undefined);
  }, [ctx, id, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  const run: Run = async (action, message) => {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      const updated = await action();
      setDetail(updated);
      setNotice(message ? message(updated) : t("detail.done"));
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
        <ItNav user={session.user} current={null} />
        {error ? <Alerts error={error} /> : <p className="muted">{t("loading")}</p>}
      </>
    );
  }

  const d = detail;
  const date = (v: string | null) => (v ? format.dateTime(toDate(v), "short") : "—");
  const size = (gb: number) => (gb >= 1000 ? t("detail.tb", { n: format.number(gb / 1000, { maximumFractionDigits: 1 }) }) : t("detail.gb", { n: format.number(gb) }));
  const warrantyOver = d.warranty_end !== null && d.warranty_end < new Date().toISOString().slice(0, 10);

  return (
    <>
      <ItNav user={session.user} current={null} />
      <p>
        <Link href="/it/equipment">← {t("detail.back")}</Link>
      </p>
      <h1>
        {d.hostname ?? d.designation} <AssetBadge status={d.status} /> <CriticalityBadge value={d.criticality} />
      </h1>
      <p className="muted">
        {t(`type.${d.it_type}`)} · {d.designation} · {d.inventory_number}
      </p>

      <div className="stack">
      <div className="grid">
        <section className="card">
          <h2>{t("detail.technical")}</h2>
          <dl className="facts">
            <Fact label={t("form.hostname")}>{d.hostname ?? "—"}</Fact>
            <Fact label={t("form.ip")}>{d.ip_address ?? "—"}</Fact>
            {d.mac_address && <Fact label={t("form.mac")}>{d.mac_address}</Fact>}
            <Fact label={t("form.os")}>{d.operating_system ?? "—"}</Fact>
            {d.processor && <Fact label={t("form.cpu")}>{d.processor}</Fact>}
            {d.ram_gb !== null && <Fact label={t("detail.ram")}>{size(d.ram_gb)}</Fact>}
            {d.storage_gb !== null && <Fact label={t("detail.storage")}>{size(d.storage_gb)}</Fact>}
            <Fact label={t("detail.brandModel")}>{[d.brand, d.model].filter(Boolean).join(" ") || "—"}</Fact>
            <Fact label={t("form.serial")}>{d.serial_number ?? "—"}</Fact>
            <Fact label={t("detail.site")}>
              {d.site.code} – {d.site.name}
            </Fact>
            {d.rack_location && <Fact label={t("form.rack")}>{d.rack_location}</Fact>}
            {d.location_detail && <Fact label={t("form.location")}>{d.location_detail}</Fact>}
            {d.department && <Fact label={t("form.department")}>{d.department.name}</Fact>}
          </dl>
          {d.notes && <p className="small">{d.notes}</p>}
          <p className="actions">
            {d.can.edit && (
              <Link href={`/it/equipment/${d.id}/edit`} className="button-link secondary">
                {t("detail.edit")}
              </Link>
            )}
            {d.can.report && (
              <Link href={`/maintenance/new?asset=${d.id}`} className="button-link secondary">
                {t("detail.reportFault")}
              </Link>
            )}
          </p>
        </section>

        <section className="card">
          <h2>{t("detail.acquisition")}</h2>
          <dl className="facts">
            <Fact label={t("form.purchaseOrder")}>
              {d.purchase_order ? (
                <Link href={`/procurement/orders/${d.purchase_order.id}`}>
                  {d.purchase_order.number}
                  {d.purchase_order.supplier && ` – ${d.purchase_order.supplier}`}
                </Link>
              ) : (
                "—"
              )}
            </Fact>
            <Fact label={t("form.acquisitionDate")}>{date(d.acquisition_date)}</Fact>
            <Fact label={t("form.acquisitionValue")}>
              {d.acquisition_value === null ? "—" : format.number(d.acquisition_value, { style: "currency", currency: d.currency })}
            </Fact>
            {d.funding_source && <Fact label={t("form.funding")}>{d.funding_source}</Fact>}
            <Fact label={t("form.warranty")}>
              {date(d.warranty_end)} {warrantyOver && <Badge tone="danger">{t("expiry.expired")}</Badge>}
            </Fact>
            <Fact label={t("form.condition")}>{ta(`condition.${d.condition}`)}</Fact>
          </dl>
          <div className="asset-label">
            <QrCode value={d.qr_payload} label={ta("detail.qrAlt", { number: d.inventory_number })} size={96} />
            <p className="small">
              {t("detail.assetSheet")}{" "}
              <Link href={`/assets/${d.id}`}>{d.inventory_number}</Link>
            </p>
          </div>
        </section>

        <section className="card">
          <h2>{t("detail.assignment")}</h2>
          {d.current_assignment ? (
            <p>
              <strong>{[d.current_assignment.assignee?.full_name, d.current_assignment.department?.name].filter(Boolean).join(" · ")}</strong>
              <br />
              <span className="muted small">
                {ta("detail.document", { number: d.current_assignment.document_number })} ·{" "}
                {ta("detail.since", { date: date(d.current_assignment.assigned_at) })}
              </span>
            </p>
          ) : (
            <p className="muted">{t("detail.notAssigned")}</p>
          )}
          <Alerts notice={notice} error={error} />
          <Actions detail={d} ctx={session} options={options} run={run} pending={pending} />
        </section>
      </div>

      <div className="grid">
        <section className="card">
          <h2>{t("detail.licenses")}</h2>
          {d.licenses.length === 0 ? (
            <p className="muted">{t("detail.noLicense")}</p>
          ) : (
            <ul className="history">
              {d.licenses.map((l) => (
                <li key={l.id}>
                  <Link href={`/it/licenses/${l.id}`}>
                    <strong>{l.name}</strong>
                  </Link>
                  {l.version && ` ${l.version}`}
                  <div className="muted small">
                    {l.number} · {l.valid_to ? t("detail.until", { date: date(l.valid_to) }) : t("expiry.none")}
                  </div>
                </li>
              ))}
            </ul>
          )}
          {d.can.manage_licenses && (
            <p className="small">
              <Link href="/it/licenses">{t("detail.manageLicenses")}</Link>
            </p>
          )}
        </section>

        <section className="card">
          <h2>{t("detail.contracts")}</h2>
          {d.contracts.length === 0 ? (
            <p className="muted">{t("detail.noContract")}</p>
          ) : (
            <ul className="history">
              {d.contracts.map((c) => (
                <li key={c.id}>
                  <Link href={`/it/contracts/${c.id}`}>
                    <strong>{c.title}</strong>
                  </Link>
                  <div className="muted small">
                    {t(`contractType.${c.contract_type}`)} · {c.supplier ?? "—"} · {t("detail.until", { date: date(c.end_date) })}
                  </div>
                  {c.service_level && <div className="small">{c.service_level}</div>}
                </li>
              ))}
            </ul>
          )}
        </section>

        <section className="card">
          <h2>{t("detail.tickets")}</h2>
          {d.tickets.length === 0 ? (
            <p className="muted">{t("detail.noTicket")}</p>
          ) : (
            <ul className="history">
              {d.tickets.map((k) => (
                <li key={k.id}>
                  <Link href={`/maintenance/${k.id}`}>
                    <strong>{k.number}</strong>
                  </Link>{" "}
                  <Badge>{tm(`status.${k.status}`)}</Badge>
                  <div className="small">{k.description}</div>
                  <div className="muted small">
                    {format.dateTime(new Date(k.created_at), "short")}
                    {k.technician && ` · ${k.technician}`}
                  </div>
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>

      </div>

      <h2>{t("detail.history")}</h2>
      {d.assignments.length === 0 ? (
        <p className="muted">{t("detail.neverAssigned")}</p>
      ) : (
        <ul className="history">
          {d.assignments.map((a) => (
            <li key={a.id}>
              <strong>{a.document_number}</strong> · {[a.assignee?.full_name, a.department?.name].filter(Boolean).join(" · ")} ·{" "}
              {ta("detail.since", { date: date(a.assigned_at) })}
              {a.returned_at && ` · ${ta("detail.returned", { date: date(a.returned_at), condition: a.return_condition ? ta(`condition.${a.return_condition}`) : "—" })}`}
              <div className="muted small">{ta("detail.by", { name: a.assigned_by })}</div>
            </li>
          ))}
        </ul>
      )}
    </>
  );
}

type ActionProps = { detail: Detail; ctx: SessionContext; options: ItOptions | null; run: Run; pending: boolean };

/** Attribuer le matériel à un agent (bon d'affectation) ou enregistrer son retour. */
function Actions({ detail: d, ctx, options, run, pending }: ActionProps) {
  const t = useTranslations("It");
  const ta = useTranslations("Assets");
  const [assignee, setAssignee] = useState("");
  const [department, setDepartment] = useState("");
  const [note, setNote] = useState("");
  const [condition, setCondition] = useState<AssetCondition>("BON");
  if (!d.can.assign && !d.can.return) return null;
  const users = options?.users.filter((u) => u.organization_id === d.organization.id) ?? [];
  const departments = options?.departments.filter((x) => x.organization_id === d.organization.id) ?? [];

  if (d.can.assign) {
    return (
      <form
        className="form-grid"
        onSubmit={(e) => {
          e.preventDefault();
          void run(
            () => itApi.assign(ctx, d.id, { assignee_user_id: assignee ? Number(assignee) : null, department_id: department ? Number(department) : null, note: note.trim() || undefined }),
            (u) => t("detail.assigned", { number: u.current_assignment?.document_number ?? "" }),
          );
        }}
      >
        <h3 className="wide">{t("detail.assign")}</h3>
        <label>
          {t("detail.agent")}
          <select value={assignee} onChange={(e) => setAssignee(e.target.value)}>
            <option value="">{ta("actions.nobody")}</option>
            {users.map((u) => (
              <option key={u.id} value={u.id}>
                {u.full_name}
              </option>
            ))}
          </select>
        </label>
        <label>
          {t("form.department")}
          <select value={department} onChange={(e) => setDepartment(e.target.value)}>
            <option value="">{ta("actions.nobody")}</option>
            {departments.map((x) => (
              <option key={x.id} value={x.id}>
                {x.code} – {x.name}
              </option>
            ))}
          </select>
        </label>
        <label className="wide">
          {ta("actions.note")}
          <input value={note} onChange={(e) => setNote(e.target.value)} />
        </label>
        <div className="actions wide">
          <button type="submit" disabled={pending || (!assignee && !department)}>
            {ta("actions.confirmAssign")}
          </button>
        </div>
      </form>
    );
  }

  return (
    <form
      className="form-grid"
      onSubmit={(e) => {
        e.preventDefault();
        void run(() => itApi.returnEquipment(ctx, d.id, condition, note.trim() || undefined), () => t("detail.returnedDone"));
      }}
    >
      <h3 className="wide">{ta("actions.return")}</h3>
      <label>
        {ta("actions.returnCondition")}
        <select value={condition} onChange={(e) => setCondition(e.target.value as AssetCondition)}>
          {(options?.conditions ?? ["BON"]).map((x) => (
            <option key={x} value={x}>
              {ta(`condition.${x}`)}
            </option>
          ))}
        </select>
      </label>
      <label>
        {ta("actions.note")}
        <input value={note} onChange={(e) => setNote(e.target.value)} />
      </label>
      <div className="actions wide">
        <button type="submit" disabled={pending}>
          {ta("actions.confirmReturn")}
        </button>
      </div>
    </form>
  );
}
