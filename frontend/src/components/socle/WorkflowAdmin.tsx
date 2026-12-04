"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { ApiError } from "@/lib/auth";
import { parseNumber } from "@/lib/procurement";
import { workflowApi, type DocumentType, type Workflow, type WorkflowInput, type WorkflowOptions, type WorkflowStep } from "@/lib/socle";
import { Alerts, Badge } from "../common/ui";
import { useSession, type SessionContext } from "../useSession";
import { SocleNav } from "./SocleNav";

/** Circuits de validation (RG-04) : tranches de montant, étapes, rôle et périmètre du valideur. */
export function WorkflowAdmin() {
  const t = useTranslations("Socle");
  const format = useFormatter();
  const ctx = useSession();
  const [rows, setRows] = useState<Workflow[] | null>(null);
  const [options, setOptions] = useState<WorkflowOptions | null>(null);
  const [editing, setEditing] = useState<Workflow | "new" | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    const fail = (e: unknown) => setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    workflowApi.list(ctx).then(setRows).catch(fail);
    workflowApi.options(ctx).then(setOptions).catch(fail);
  }, [ctx, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;
  const money = (v: number) => format.number(v, "usd");
  const range = (w: Workflow) =>
    w.max_amount === null ? t("workflows.from", { min: money(w.min_amount) }) : t("workflows.range", { min: money(w.min_amount), max: money(w.max_amount) });

  const saved = async (w: Workflow, created: boolean) => {
    setRows(await workflowApi.list(session));
    setEditing(null);
    setNotice(t(created ? "workflows.created" : "workflows.saved", { name: w.name }));
  };

  return (
    <>
      <SocleNav user={session.user} current="workflows" />
      <h1>{t("workflows.title")}</h1>
      <p className="muted">{t("workflows.intro")}</p>
      <Alerts error={error} notice={notice} />
      {editing === null && options && (
        <p>
          <button type="button" onClick={() => { setNotice(null); setEditing("new"); }}>
            {t("workflows.new")}
          </button>
        </p>
      )}
      {editing !== null && options && (
        <WorkflowEditor ctx={session} options={options} workflow={editing === "new" ? null : editing} onCancel={() => setEditing(null)} onSaved={saved} />
      )}
      {rows === null ? (
        <p className="muted">{t("loading")}</p>
      ) : (
        rows.map((w) => (
          <section key={w.id} className={w.is_active ? "card" : "card inactive"}>
            <h2>
              {w.name} <Badge>{w.organization.code}</Badge> {w.is_emergency && <Badge tone="danger">{t("workflows.emergency")}</Badge>}{" "}
              {!w.is_active && <Badge>{t("workflows.inactive")}</Badge>}
            </h2>
            <p className="muted small">
              {t(`documentType.${w.document_type}`)} · {range(w)}
            </p>
            <ol className="steps">
              {w.steps.map((s) => (
                <li key={s.id}>
                  <strong>{s.name}</strong> · {s.approver_role} · {t(`scope.${s.scope_resolution}`)}
                  {s.sla_hours !== null && <span className="muted"> · {t("workflows.sla", { hours: s.sla_hours })}</span>}
                </li>
              ))}
            </ol>
            {editing === null && (
              <button type="button" className="secondary" onClick={() => { setNotice(null); setEditing(w); }}>
                {t("workflows.edit")}
              </button>
            )}
          </section>
        ))
      )}
    </>
  );
}

type Draft = Omit<WorkflowStep, "step_order"> & { key: string };

function WorkflowEditor({ ctx, options, workflow, onCancel, onSaved }: {
  ctx: SessionContext; options: WorkflowOptions; workflow: Workflow | null; onCancel: () => void; onSaved: (w: Workflow, created: boolean) => Promise<void>;
}) {
  const t = useTranslations("Socle");
  const [org, setOrg] = useState(String(options.organizations[0]?.id ?? ""));
  const [docType, setDocType] = useState<DocumentType>("DEMANDE_LOGISTIQUE");
  const [emergency, setEmergency] = useState(false);
  const [name, setName] = useState(workflow?.name ?? "");
  const [min, setMin] = useState(String(workflow?.min_amount ?? 0));
  const [max, setMax] = useState(workflow?.max_amount === null || workflow === null ? "" : String(workflow.max_amount));
  const [active, setActive] = useState(workflow?.is_active ?? true);
  const [steps, setSteps] = useState<Draft[]>(
    workflow?.steps.map((s) => ({ ...s, key: `s${s.id}` })) ?? [{ key: "n0", name: "", approver_role: "RESP_LOG", scope_resolution: "ORGANISATION", sla_hours: null }],
  );
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  const change = (i: number, patch: Partial<Draft>) => setSteps((list) => list.map((s, j) => (j === i ? { ...s, ...patch } : s)));
  const move = (i: number, d: -1 | 1) =>
    setSteps((list) => {
      const copy = [...list];
      [copy[i], copy[i + d]] = [copy[i + d], copy[i]];
      return copy;
    });

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setPending(true);
    setError(null);
    const body: WorkflowInput = {
      name, min_amount: parseNumber(min || "0"), max_amount: max.trim() === "" ? null : parseNumber(max), is_active: active,
      steps: steps.map(({ id, name: n, approver_role, scope_resolution, sla_hours }) => ({ ...(id ? { id } : {}), name: n, approver_role, scope_resolution, sla_hours })),
    };
    try {
      const saved = workflow
        ? await workflowApi.update(ctx, workflow.id, body)
        : await workflowApi.create(ctx, { ...body, organization_id: Number(org), document_type: docType, is_emergency: emergency });
      await onSaved(saved, workflow === null);
    } catch (err) {
      setError(err instanceof ApiError ? err.userMessage : t("networkError"));
      setPending(false);
    }
  };

  return (
    <form className="card form-grid" onSubmit={submit}>
      <h2 className="wide">{workflow ? t("workflows.editTitle", { name: workflow.name }) : t("workflows.new")}</h2>
      <div className="wide">
        <Alerts error={error} />
      </div>
      {workflow === null && (
        <>
          <label>
            {t("workflows.organization")}
            <select value={org} onChange={(e) => setOrg(e.target.value)}>
              {options.organizations.map((o) => (
                <option key={o.id} value={o.id}>
                  {o.code}
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("workflows.documentType")}
            <select value={docType} onChange={(e) => setDocType(e.target.value as DocumentType)}>
              {options.document_types.map((d) => (
                <option key={d} value={d}>
                  {t(`documentType.${d}`)}
                </option>
              ))}
            </select>
          </label>
          <label className="checkbox">
            <input type="checkbox" checked={emergency} onChange={(e) => setEmergency(e.target.checked)} /> {t("workflows.isEmergency")}
          </label>
        </>
      )}
      <label className="wide">
        {t("workflows.name")}
        <input required minLength={3} maxLength={200} value={name} onChange={(e) => setName(e.target.value)} />
      </label>
      <label>
        {t("workflows.min")}
        <input inputMode="decimal" value={min} onChange={(e) => setMin(e.target.value)} />
      </label>
      <label>
        {t("workflows.max")}
        <input inputMode="decimal" value={max} onChange={(e) => setMax(e.target.value)} placeholder={t("workflows.noMax")} />
      </label>
      <label className="checkbox">
        <input type="checkbox" checked={active} onChange={(e) => setActive(e.target.checked)} /> {t("workflows.active")}
      </label>
      <fieldset className="wide">
        <legend>{t("workflows.steps")}</legend>
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>#</th>
                <th>{t("workflows.stepName")}</th>
                <th>{t("workflows.role")}</th>
                <th>{t("workflows.scopeLabel")}</th>
                <th>{t("workflows.slaHours")}</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {steps.map((s, i) => (
                <tr key={s.key}>
                  <td>{i + 1}</td>
                  <td>
                    <input aria-label={t("workflows.stepNameOf", { n: i + 1 })} required minLength={2} maxLength={100} value={s.name} onChange={(e) => change(i, { name: e.target.value })} />
                  </td>
                  <td>
                    <select aria-label={t("workflows.roleOf", { n: i + 1 })} value={s.approver_role} onChange={(e) => change(i, { approver_role: e.target.value })}>
                      {options.roles.map((r) => (
                        <option key={r} value={r}>
                          {r}
                        </option>
                      ))}
                    </select>
                  </td>
                  <td>
                    <select aria-label={t("workflows.scopeOf", { n: i + 1 })} value={s.scope_resolution} onChange={(e) => change(i, { scope_resolution: e.target.value as Draft["scope_resolution"] })}>
                      {options.scopes.map((sc) => (
                        <option key={sc} value={sc}>
                          {t(`scope.${sc}`)}
                        </option>
                      ))}
                    </select>
                  </td>
                  <td className="num">
                    <input inputMode="numeric" aria-label={t("workflows.slaOf", { n: i + 1 })} value={s.sla_hours ?? ""} onChange={(e) => change(i, { sla_hours: e.target.value === "" ? null : Number(e.target.value) })} />
                  </td>
                  <td className="nowrap">
                    <button type="button" className="secondary small" disabled={i === 0} onClick={() => move(i, -1)} aria-label={t("workflows.up")}>↑</button>{" "}
                    <button type="button" className="secondary small" disabled={i === steps.length - 1} onClick={() => move(i, 1)} aria-label={t("workflows.down")}>↓</button>{" "}
                    <button type="button" className="secondary small" disabled={s.in_use || steps.length === 1} title={s.in_use ? t("workflows.inUse") : undefined}
                      onClick={() => setSteps((list) => list.filter((_, j) => j !== i))}>
                      {t("workflows.remove")}
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <button type="button" className="secondary" onClick={() => setSteps((list) => [...list, { key: `n${Date.now()}`, name: "", approver_role: "RESP_LOG", scope_resolution: "ORGANISATION", sla_hours: null }])}>
          {t("workflows.addStep")}
        </button>
        <p className="small muted">{t("workflows.stepsHint")}</p>
      </fieldset>
      <div className="wide">
        <button type="submit" disabled={pending}>{pending ? t("workflows.saving") : t("workflows.save")}</button>{" "}
        <button type="button" className="secondary" onClick={onCancel}>{t("workflows.cancel")}</button>
      </div>
    </form>
  );
}
