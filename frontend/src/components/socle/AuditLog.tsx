"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { ApiError } from "@/lib/auth";
import { auditApi, type AuditEntry } from "@/lib/socle";
import { Alerts, Badge, toDate } from "../common/ui";
import { useSession } from "../useSession";
import { SocleNav } from "./SocleNav";

export const AUDITED = [
  "organizations", "sites", "warehouses", "users", "user_role_scopes", "products", "stock_lots", "stock_balances", "stock_movements",
  "stock_reservations", "inventories", "transfers", "logistics_requests", "request_items", "purchase_requests", "purchase_orders",
  "deliveries", "assets", "asset_assignments", "asset_disposals", "vehicles", "missions", "fuel_records", "maintenance_tickets",
  "emergency_operations", "approvals", "workflow_definitions", "workflow_steps", "reports", "organization_modules",
  "it_assets", "it_contracts", "it_contract_assets", "software_licenses", "license_assignments",
] as const;
type Audited = (typeof AUDITED)[number];
const isAudited = (e: string): e is Audited => (AUDITED as readonly string[]).includes(e);

type Filters = { entity: string; entity_id: string; user_id: string; action: string; from: string; to: string };
const EMPTY: Filters = { entity: "", entity_id: "", user_id: "", action: "", from: "", to: "" };
const actionTone = { INSERT: "ok", UPDATE: "warn", DELETE: "danger", EXPORT: undefined, SUSPENSION_AUTO: "warn" } as const;

const ISO_DATE = /^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?/;
/** Champs redondants avec la colonne « Quand » lors d'une création. */
const HIDDEN_ON_INSERT = new Set(["id", "created_at", "updated_at"]);

function clip(s: string): string {
  return s.length > 80 ? `${s.slice(0, 77)}…` : s;
}

/** Journal d'audit (RG-03) : qui a changé quoi, quand, depuis où. Lecture seule. */
export function AuditLog() {
  const t = useTranslations("Socle");
  const format = useFormatter();
  const ctx = useSession();
  const [options, setOptions] = useState<Awaited<ReturnType<typeof auditApi.options>> | null>(null);
  const [draft, setDraft] = useState<Filters>(EMPTY);
  const [filters, setFilters] = useState<Filters>(EMPTY);
  const [rows, setRows] = useState<AuditEntry[] | null>(null);
  const [next, setNext] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    const fail = (e: unknown) => setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    auditApi.options(ctx).then(setOptions).catch(fail);
  }, [ctx, t]);

  useEffect(() => {
    if (!ctx) return;
    setRows(null);
    auditApi
      .list(ctx, filters)
      .then((r) => {
        setRows(r.data);
        setNext(r.next_cursor);
      })
      .catch((e) => {
        setRows([]);
        setError(e instanceof ApiError ? e.userMessage : t("networkError"));
      });
  }, [ctx, filters, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;
  const entity = (e: string) => (isAudited(e) ? t(`entity.${e}`) : e);
  // Libellé traduit du champ ; le nom technique reste en infobulle.
  const label = (field: string) => (t.has(`field.${field}` as "field.status") ? t(`field.${field}` as "field.status") : field);
  const show = (value: unknown): string => {
    if (value === null || value === undefined || value === "") return "∅";
    if (typeof value === "boolean") return value ? t("yes") : t("no");
    if (typeof value === "string" && ISO_DATE.test(value) && !Number.isNaN(Date.parse(value))) {
      return value.length > 10 ? format.dateTime(toDate(value), "withTime") : format.dateTime(toDate(value), "short");
    }
    return clip(typeof value === "string" ? value : JSON.stringify(value));
  };
  const visible = (r: AuditEntry) => (r.action === "INSERT" ? r.changes.filter((c) => !HIDDEN_ON_INSERT.has(c.field)) : r.changes);
  const set = (k: keyof Filters) => (e: { target: { value: string } }) => setDraft((d) => ({ ...d, [k]: e.target.value }));
  const submit = (e: FormEvent) => {
    e.preventDefault();
    setError(null);
    setFilters(draft);
  };
  const more = async () => {
    if (!next) return;
    const r = await auditApi.list(session, { ...filters, cursor: next });
    setRows((list) => [...(list ?? []), ...r.data]);
    setNext(r.next_cursor);
  };

  return (
    <>
      <SocleNav user={session.user} current="audit" />
      <h1>{t("audit.title")}</h1>
      <p className="muted">{t("audit.intro")}</p>
      <form className="card form-grid" onSubmit={submit}>
        <label>
          {t("audit.entity")}
          <select value={draft.entity} onChange={set("entity")}>
            <option value="">{t("audit.all")}</option>
            {options?.entities.map((e) => (
              <option key={e} value={e}>
                {entity(e)}
              </option>
            ))}
          </select>
        </label>
        <label>
          {t("audit.entityId")}
          <input inputMode="numeric" value={draft.entity_id} onChange={set("entity_id")} />
        </label>
        <label>
          {t("audit.user")}
          <select value={draft.user_id} onChange={set("user_id")}>
            <option value="">{t("audit.all")}</option>
            {options?.users.map((u) => (
              <option key={u.id} value={u.id}>
                {u.full_name}
              </option>
            ))}
          </select>
        </label>
        <label>
          {t("audit.action")}
          <select value={draft.action} onChange={set("action")}>
            <option value="">{t("audit.all")}</option>
            {options?.actions.map((a) => (
              <option key={a} value={a}>
                {t(`action.${a}`)}
              </option>
            ))}
          </select>
        </label>
        <label>
          {t("audit.from")}
          <input type="date" value={draft.from} onChange={set("from")} />
        </label>
        <label>
          {t("audit.to")}
          <input type="date" value={draft.to} onChange={set("to")} />
        </label>
        <div className="wide">
          <button type="submit">{t("audit.apply")}</button>{" "}
          <button type="button" className="secondary" onClick={() => { setDraft(EMPTY); setFilters(EMPTY); }}>
            {t("audit.reset")}
          </button>
        </div>
      </form>
      <Alerts error={error} />
      {rows === null ? (
        <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("audit.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table className="audit">
            <thead>
              <tr>
                <th>{t("audit.when")}</th>
                <th>{t("audit.user")}</th>
                <th>{t("audit.action")}</th>
                <th>{t("audit.record")}</th>
                <th>{t("audit.changes")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id}>
                  <td className="nowrap">{format.dateTime(toDate(r.created_at), "withTime")}</td>
                  <td>
                    {r.user?.full_name ?? <span className="muted">{t("audit.system")}</span>}
                    {r.ip_address && <div className="small muted">{r.ip_address}</div>}
                  </td>
                  <td>
                    <Badge tone={actionTone[r.action]}>{t(`action.${r.action}`)}</Badge>
                  </td>
                  <td>
                    {entity(r.entity)}
                    {r.entity_id !== null && ` #${r.entity_id}`}
                    {r.organization_code && <div className="small muted">{r.organization_code}</div>}
                  </td>
                  <td>
                    {visible(r).length === 0 ? (
                      <span className="muted">—</span>
                    ) : (
                      <ul className="changes">
                        {visible(r).map((c) => (
                          <li key={c.field}>
                            <span className="change-field" title={c.field}>{label(c.field)}</span>{" : "}
                            {r.action === "UPDATE" ? (
                              <>
                                <del>{show(c.old)}</del> → <ins>{show(c.new)}</ins>
                              </>
                            ) : (
                              show(r.action === "DELETE" ? c.old : c.new)
                            )}
                          </li>
                        ))}
                      </ul>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {next && (
        <button type="button" className="secondary" onClick={() => void more()}>
          {t("audit.more")}
        </button>
      )}
    </>
  );
}
