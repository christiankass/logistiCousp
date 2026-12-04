"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { assetsApi, type AssetCondition, type AssetDetail as Detail, type AssetOptions, type DisposalMode } from "@/lib/assets";
import { ApiError } from "@/lib/auth";
import { parseNumber } from "@/lib/procurement";
import { Alerts, Fact, toDate } from "../common/ui";
import { useSession, type SessionContext } from "../useSession";
import { AssetBadge, AssetNav } from "./AssetNav";
import { QrCode } from "./QrLabel";

type Run = (action: () => Promise<Detail>, message?: (d: Detail) => string) => Promise<boolean>;

/** Fiche d'un équipement : étiquette QR, affectation, retour, transfert, réforme et historique. */
export function AssetDetail({ id }: { id: number }) {
  const t = useTranslations("Assets");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [options, setOptions] = useState<AssetOptions | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    assetsApi.get(ctx, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    assetsApi.options(ctx).then(setOptions).catch(() => undefined);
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
      setNotice(message ? message(updated) : t("actions.done"));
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
        <AssetNav user={session.user} current={null} />
        {error ? <Alerts error={error} /> : <p className="muted">{t("loading")}</p>}
      </>
    );
  }

  const d = detail;
  const date = (v: string | null) => (v ? format.dateTime(toDate(v), "short") : "—");

  return (
    <>
      <AssetNav user={session.user} current={null} />
      <p>
        <Link href="/assets">← {t("detail.back")}</Link>
      </p>
      <h1>
        {d.inventory_number} <AssetBadge status={d.status} />
      </h1>
      <p className="muted">{d.designation}</p>

      <div className="grid">
        <section className="card">
          <h2>{t("detail.facts")}</h2>
          <dl className="facts">
            <Fact label={t("detail.category")}>{d.category.name}</Fact>
            <Fact label={t("detail.site")}>
              {d.site.code} – {d.site.name}
            </Fact>
            {d.department && <Fact label={t("detail.department")}>{d.department.name}</Fact>}
            {d.location_detail && <Fact label={t("detail.location")}>{d.location_detail}</Fact>}
            <Fact label={t("detail.brandModel")}>{[d.brand, d.model].filter(Boolean).join(" ") || "—"}</Fact>
            <Fact label={t("detail.serial")}>{d.serial_number ?? "—"}</Fact>
            <Fact label={t("detail.condition")}>{t(`condition.${d.condition}`)}</Fact>
            <Fact label={t("detail.acquired")}>{date(d.acquisition_date)}</Fact>
            <Fact label={t("detail.value")}>
              {d.acquisition_value === null ? "—" : format.number(d.acquisition_value, { style: "currency", currency: d.currency })}
            </Fact>
            {d.funding_source && <Fact label={t("detail.funding")}>{d.funding_source}</Fact>}
            {d.warranty_end && <Fact label={t("detail.warranty")}>{date(d.warranty_end)}</Fact>}
          </dl>
          <p className="actions">
            {d.can.edit && (
              <Link href={`/assets/${d.id}/edit`} className="button-link secondary">
                {t("detail.edit")}
              </Link>
            )}
            {(d.status === "DISPONIBLE" || d.status === "AFFECTE") && session.user.modules.some((m) => m.code === "MNT") && (
              <Link href={`/maintenance/new?asset=${d.id}`} className="button-link secondary">
                {t("detail.reportBreakdown")}
              </Link>
            )}
          </p>
        </section>

        <section className="card label-card">
          <h2>{t("detail.label")}</h2>
          <div className="asset-label">
            <QrCode value={d.qr_payload} label={t("detail.qrAlt", { number: d.inventory_number })} />
            <div>
              <strong>{d.inventory_number}</strong>
              <div className="small">{d.designation}</div>
              <div className="muted small">{d.organization.code} · {d.site.code}</div>
            </div>
          </div>
          <p className="muted small">{t("detail.labelHint")}</p>
          <button type="button" className="secondary" onClick={() => window.print()}>
            {t("detail.print")}
          </button>
        </section>

        <section className="card">
          <h2>{t("detail.currentAssignment")}</h2>
          {d.current_assignment ? (
            <p>
              <strong>{[d.current_assignment.assignee?.full_name, d.current_assignment.department?.name].filter(Boolean).join(" · ")}</strong>
              <br />
              <span className="muted small">
                {t("detail.document", { number: d.current_assignment.document_number })} · {t("detail.since", { date: date(d.current_assignment.assigned_at) })}
              </span>
            </p>
          ) : (
            <p className="muted">{t("detail.noAssignment")}</p>
          )}
          {d.disposal && (
            <>
              <h3>{t("detail.disposal")}</h3>
              <p>
                <strong>{t("detail.pv", { number: d.disposal.pv_number })}</strong> · {t(`disposalMode.${d.disposal.disposal_mode}`)}
                <br />
                {d.disposal.reason}
                <br />
                <span className="muted small">
                  {t("detail.proposedBy", { name: d.disposal.proposed_by })}
                  {d.disposal.approved_by && ` · ${t("detail.approvedBy", { name: d.disposal.approved_by, date: date(d.disposal.approved_at) })}`}
                </span>
              </p>
              {!d.disposal.approved_by && <p className="muted small">{t("detail.awaitingDecision")}</p>}
            </>
          )}
          {d.status === "REFORME" && <p className="muted small">{t("detail.reformed")}</p>}
        </section>
      </div>

      <Alerts notice={notice} error={error} />
      <Actions detail={d} ctx={session} options={options} run={run} pending={pending} />

      <h2>{t("detail.assignments")}</h2>
      {d.assignments.length === 0 ? (
        <p className="muted">{t("detail.noAssignment")}</p>
      ) : (
        <ul className="history">
          {d.assignments.map((a) => (
            <li key={a.id}>
              <strong>{a.document_number}</strong> · {[a.assignee?.full_name, a.department?.name].filter(Boolean).join(" · ")} ·{" "}
              {t("detail.since", { date: date(a.assigned_at) })}
              {a.returned_at && ` · ${t("detail.returned", { date: date(a.returned_at), condition: a.return_condition ? t(`condition.${a.return_condition}`) : "—" })}`}
              <div className="muted small">{t("detail.by", { name: a.assigned_by })}</div>
            </li>
          ))}
        </ul>
      )}

      <h2>{t("detail.events")}</h2>
      <ul className="history">
        {d.events.map((e, n) => (
          <li key={n}>
            <strong>{t(`event.${e.type}`)}</strong>
            {e.to_status && e.from_status !== e.to_status && ` · ${t(`status.${e.to_status}`)}`} · {format.dateTime(new Date(e.at), "withTime")}
            <div className="muted small">{t("detail.by", { name: e.by })}</div>
          </li>
        ))}
      </ul>
    </>
  );
}

type ActionProps = { detail: Detail; ctx: SessionContext; options: AssetOptions | null; run: Run; pending: boolean };

function Actions({ detail: d, ctx, options, run, pending }: ActionProps) {
  const t = useTranslations("Assets");
  const [assignee, setAssignee] = useState("");
  const [department, setDepartment] = useState("");
  const [note, setNote] = useState("");
  const [condition, setCondition] = useState<AssetCondition>("BON");
  const [site, setSite] = useState("");
  const [reason, setReason] = useState("");
  const [mode, setMode] = useState<DisposalMode>("DESTRUCTION");
  const [residual, setResidual] = useState("");
  const [comment, setComment] = useState("");
  const c = d.can;
  if (!c.assign && !c.return && !c.transfer && !c.dispose && !c.decide_disposal) return null;

  const users = options?.users.filter((u) => u.organization_id === d.organization.id) ?? [];
  const departments = options?.departments.filter((x) => x.organization_id === d.organization.id) ?? [];
  const sites = options?.sites.filter((s) => s.manage && s.organization_id === d.organization.id && s.id !== d.site.id) ?? [];

  return (
    <section className="card actions-card">
      <h2>{t("actions.title")}</h2>

      {c.assign && (
        <form
          className="form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void run(
              () => assetsApi.assign(ctx, d.id, {
                assignee_user_id: assignee ? Number(assignee) : null, department_id: department ? Number(department) : null, note: note.trim() || undefined,
              }),
              (u) => t("actions.assigned", { number: u.current_assignment?.document_number ?? "" }),
            );
          }}
        >
          <h3 className="wide">{t("actions.assign")}</h3>
          <label>
            {t("actions.assignee")}
            <select value={assignee} onChange={(e) => setAssignee(e.target.value)}>
              <option value="">{t("actions.nobody")}</option>
              {users.map((u) => (
                <option key={u.id} value={u.id}>
                  {u.full_name}
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("actions.department")}
            <select value={department} onChange={(e) => setDepartment(e.target.value)}>
              <option value="">{t("actions.nobody")}</option>
              {departments.map((x) => (
                <option key={x.id} value={x.id}>
                  {x.code} – {x.name}
                </option>
              ))}
            </select>
          </label>
          <label className="wide">
            {t("actions.note")}
            <input value={note} onChange={(e) => setNote(e.target.value)} />
          </label>
          <div className="actions wide">
            <button type="submit" disabled={pending || (!assignee && !department)}>
              {t("actions.confirmAssign")}
            </button>
          </div>
        </form>
      )}

      {c.return && (
        <form
          className="form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => assetsApi.returnAsset(ctx, d.id, condition, note.trim() || undefined));
          }}
        >
          <h3 className="wide">{t("actions.return")}</h3>
          <label>
            {t("actions.returnCondition")}
            <select value={condition} onChange={(e) => setCondition(e.target.value as AssetCondition)}>
              {(options?.conditions ?? ["BON"]).map((x) => (
                <option key={x} value={x}>
                  {t(`condition.${x}`)}
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("actions.note")}
            <input value={note} onChange={(e) => setNote(e.target.value)} />
          </label>
          <div className="actions wide">
            <button type="submit" disabled={pending}>
              {t("actions.confirmReturn")}
            </button>
          </div>
        </form>
      )}

      {c.transfer && sites.length > 0 && (
        <form
          className="form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => assetsApi.transfer(ctx, d.id, { site_id: Number(site) }));
          }}
        >
          <h3 className="wide">{t("actions.transfer")}</h3>
          <label>
            {t("actions.targetSite")}
            <select required value={site} onChange={(e) => setSite(e.target.value)}>
              <option value="" />
              {sites.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.code} – {s.name}
                </option>
              ))}
            </select>
          </label>
          <div className="actions wide">
            <button type="submit" className="secondary" disabled={pending || !site}>
              {t("actions.confirmTransfer")}
            </button>
          </div>
        </form>
      )}

      {c.dispose && (
        <form
          className="form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => assetsApi.proposeDisposal(ctx, d.id, {
              reason: reason.trim(), disposal_mode: mode, residual_value: residual.trim() ? parseNumber(residual) : null,
            }));
          }}
        >
          <h3 className="wide">{t("actions.dispose")}</h3>
          <label className="wide">
            {t("actions.reason")}
            <input required minLength={5} value={reason} onChange={(e) => setReason(e.target.value)} />
          </label>
          <label>
            {t("actions.mode")}
            <select value={mode} onChange={(e) => setMode(e.target.value as DisposalMode)}>
              {(options?.disposal_modes ?? ["DESTRUCTION"]).map((x) => (
                <option key={x} value={x}>
                  {t(`disposalMode.${x}`)}
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("actions.residual")}
            <input value={residual} onChange={(e) => setResidual(e.target.value)} />
          </label>
          <div className="actions wide">
            <button type="submit" className="secondary" disabled={pending || reason.trim().length < 5}>
              {t("actions.confirmDispose")}
            </button>
          </div>
        </form>
      )}

      {c.decide_disposal && (
        <div className="form-grid">
          <h3 className="wide">{t("actions.decide")}</h3>
          <label className="wide">
            {t("actions.comment")}
            <input value={comment} onChange={(e) => setComment(e.target.value)} />
          </label>
          <div className="actions wide">
            <button
              type="button"
              disabled={pending}
              onClick={() => run(() => assetsApi.decideDisposal(ctx, d.id, "APPROUVE", comment.trim() || undefined), () => t("actions.reformedDone"))}
            >
              {t("actions.approve")}
            </button>
            <button
              type="button"
              className="secondary"
              disabled={pending || comment.trim().length < 3}
              onClick={() => run(() => assetsApi.decideDisposal(ctx, d.id, "REJETE", comment.trim()))}
            >
              {t("actions.reject")}
            </button>
          </div>
        </div>
      )}
    </section>
  );
}
