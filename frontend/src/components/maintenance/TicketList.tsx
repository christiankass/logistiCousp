"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { TICKET_STATUSES, maintenanceApi, type TicketSummary, type TicketView } from "@/lib/maintenance";
import { Alerts, Button, Field, FilterBar, Input, PageTitle, Select, Table, Td, TextLink, Th, Tr } from "../ui";
import { useSession } from "../useSession";
import { MaintenanceNav, PriorityBadge, TicketBadge } from "./MaintenanceNav";

/** Tickets : en cours, mes interventions, à valider, mes signalements, tous. */
export function TicketList({ view }: { view: TicketView }) {
  const t = useTranslations("Maintenance");
  const format = useFormatter();
  const ctx = useSession();
  const [status, setStatus] = useState("");
  const [q, setQ] = useState("");
  const [rows, setRows] = useState<TicketSummary[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    const timer = setTimeout(() => {
      maintenanceApi
        .tickets(ctx, { view, status, q: q.trim() })
        .then((r) => {
          setRows(r.data);
          setCursor(r.next_cursor);
        })
        .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }, q ? 300 : 0);
    return () => clearTimeout(timer);
  }, [ctx, view, status, q, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;

  async function loadMore() {
    if (!cursor) return;
    const r = await maintenanceApi.tickets(session, { view, status, q: q.trim(), cursor });
    setRows((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  return (
    <>
      <MaintenanceNav user={session.user} current={view} />
      <PageTitle>{t(`views.${view}`)}</PageTitle>
      <p className="text-muted">{t(`viewIntro.${view}`)}</p>
      <FilterBar>
        <Field>
          {t("list.search")}
          <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("list.searchPlaceholder")} />
        </Field>
        <Field>
          {t("list.statusFilter")}
          <Select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("list.allStatuses")}</option>
            {TICKET_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`status.${s}`)}
              </option>
            ))}
          </Select>
        </Field>
      </FilterBar>
      <Alerts error={error} />
      {rows === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("list.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("list.number")}</Th>
              <Th>{t("list.target")}</Th>
              <Th>{t("list.problem")}</Th>
              <Th>{t("list.technician")}</Th>
              <Th>{t("list.reported")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <Tr key={r.id}>
                <Td>
                  <TextLink href={`/maintenance/${r.id}`}>
                    <strong>{r.number}</strong>
                  </TextLink>
                  <div>
                    <TicketBadge status={r.status} /> <PriorityBadge priority={r.priority} />
                  </div>
                </Td>
                <Td>
                  {r.target.code}
                  <div className="text-xs text-muted">
                    {t(`kind.${r.target.kind}`)} · {r.target.label}
                  </div>
                </Td>
                <Td>
                  {r.description}
                  <div className="text-xs text-muted">{t(`type.${r.ticket_type}`)}</div>
                </Td>
                <Td>{r.technician?.full_name ?? r.external_provider ?? <span className="text-muted">{t("list.notAssigned")}</span>}</Td>
                <Td>
                  {format.dateTime(new Date(r.created_at), "withTime")}
                  <div className="text-xs text-muted">{r.reported_by.full_name}</div>
                </Td>
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
      {cursor && (
        <p>
          <Button type="button" variant="secondary" onClick={loadMore}>
            {t("list.loadMore")}
          </Button>
        </p>
      )}
    </>
  );
}
