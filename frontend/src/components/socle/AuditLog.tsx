"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { ApiError } from "@/lib/auth";
import { auditApi, type AuditEntry } from "@/lib/socle";
import { toDate } from "@/lib/date";
import { Alerts, Badge, Button, ButtonGroup, Field, FormGrid, Input, List, PageTitle, Select, Table, Td, Th, Tr } from "../ui";
import { useSession } from "../useSession";
import { SocleNav } from "./SocleNav";

export const AUDITED = [
  "organizations", "sites", "warehouses", "users", "user_role_scopes", "products", "stock_lots", "stock_balances", "stock_movements",
  "stock_reservations", "inventories", "transfers", "logistics_requests", "request_items", "purchase_requests", "purchase_orders",
  "deliveries", "assets", "asset_assignments", "asset_disposals", "vehicles", "missions", "fuel_records", "maintenance_tickets",
  "emergency_operations", "approvals", "workflow_definitions", "workflow_steps", "reports",
] as const;
type Audited = (typeof AUDITED)[number];
const isAudited = (e: string): e is Audited => (AUDITED as readonly string[]).includes(e);

type Filters = { entity: string; entity_id: string; user_id: string; action: string; from: string; to: string };
const EMPTY: Filters = { entity: "", entity_id: "", user_id: "", action: "", from: "", to: "" };
const actionTone = { INSERT: "ok", UPDATE: "warn", DELETE: "danger", EXPORT: undefined, SUSPENSION_AUTO: "warn" } as const;

function show(value: unknown): string {
  if (value === null || value === undefined) return "∅";
  const s = typeof value === "string" ? value : JSON.stringify(value);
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

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;
  const entity = (e: string) => (isAudited(e) ? t(`entity.${e}`) : e);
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
      <PageTitle>{t("audit.title")}</PageTitle>
      <p className="text-muted">{t("audit.intro")}</p>
      <FormGrid card onSubmit={submit}>
        <Field>
          {t("audit.entity")}
          <Select value={draft.entity} onChange={set("entity")}>
            <option value="">{t("audit.all")}</option>
            {options?.entities.map((e) => (
              <option key={e} value={e}>
                {entity(e)}
              </option>
            ))}
          </Select>
        </Field>
        <Field>
          {t("audit.entityId")}
          <Input inputMode="numeric" value={draft.entity_id} onChange={set("entity_id")} />
        </Field>
        <Field>
          {t("audit.user")}
          <Select value={draft.user_id} onChange={set("user_id")}>
            <option value="">{t("audit.all")}</option>
            {options?.users.map((u) => (
              <option key={u.id} value={u.id}>
                {u.full_name}
              </option>
            ))}
          </Select>
        </Field>
        <Field>
          {t("audit.action")}
          <Select value={draft.action} onChange={set("action")}>
            <option value="">{t("audit.all")}</option>
            {options?.actions.map((a) => (
              <option key={a} value={a}>
                {t(`action.${a}`)}
              </option>
            ))}
          </Select>
        </Field>
        <Field>
          {t("audit.from")}
          <Input type="date" value={draft.from} onChange={set("from")} />
        </Field>
        <Field>
          {t("audit.to")}
          <Input type="date" value={draft.to} onChange={set("to")} />
        </Field>
        <ButtonGroup className="col-span-full">
          <Button type="submit">{t("audit.apply")}</Button>{" "}
          <Button type="button" variant="secondary" onClick={() => { setDraft(EMPTY); setFilters(EMPTY); }}>
            {t("audit.reset")}
          </Button>
        </ButtonGroup>
      </FormGrid>
      <Alerts error={error} />
      {rows === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("audit.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("audit.when")}</Th>
              <Th>{t("audit.user")}</Th>
              <Th>{t("audit.action")}</Th>
              <Th>{t("audit.record")}</Th>
              <Th>{t("audit.changes")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <Tr key={r.id}>
                <Td className="whitespace-nowrap">{format.dateTime(toDate(r.created_at), "withTime")}</Td>
                <Td>
                  {r.user?.full_name ?? <span className="text-muted">{t("audit.system")}</span>}
                  {r.ip_address && <div className="text-xs text-muted">{r.ip_address}</div>}
                </Td>
                <Td>
                  <Badge tone={actionTone[r.action]}>{t(`action.${r.action}`)}</Badge>
                </Td>
                <Td>
                  {entity(r.entity)}
                  {r.entity_id !== null && ` #${r.entity_id}`}
                  {r.organization_code && <div className="text-xs text-muted">{r.organization_code}</div>}
                </Td>
                <Td>
                  {r.changes.length === 0 ? (
                    <span className="text-muted">—</span>
                  ) : (
                    <List className="space-y-1 pl-4 text-xs">
                      {r.changes.map((c) => (
                        <li key={c.field}>
                          <code>{c.field}</code>{" "}
                          {r.action === "UPDATE" ? (
                            <>
                              <del className="text-danger">{show(c.old)}</del> → <ins className="text-success no-underline">{show(c.new)}</ins>
                            </>
                          ) : (
                            show(r.action === "DELETE" ? c.old : c.new)
                          )}
                        </li>
                      ))}
                    </List>
                  )}
                </Td>
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
      {next && (
        <Button type="button" variant="secondary" onClick={() => void more()}>
          {t("audit.more")}
        </Button>
      )}
    </>
  );
}
