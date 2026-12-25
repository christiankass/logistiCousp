"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { REQUEST_STATUSES, requestsApi, type RequestSummary, type RequestView } from "@/lib/requests";
import { Alert, Badge, Button, Field, FilterBar, Input, PageTitle, Select, Table, Td, TextLink, Th, Tr } from "../ui";
import { useSession } from "../useSession";
import { RequestNav } from "./RequestNav";
import { StatusBadge } from "./StatusBadge";

/** Liste des demandes visibles, filtrée par vue (mes demandes, à valider, à préparer). */
export function RequestList({ view }: { view: RequestView }) {
  const t = useTranslations("Requests");
  const format = useFormatter();
  const ctx = useSession();
  const [status, setStatus] = useState("");
  const [q, setQ] = useState("");
  const [rows, setRows] = useState<RequestSummary[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    const timer = setTimeout(() => {
      requestsApi
        .list(ctx, { view, status, q: q.trim() })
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
    const r = await requestsApi.list(session, { view, status, q: q.trim(), cursor });
    setRows((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  return (
    <>
      <RequestNav user={session.user} current={view} />
      <PageTitle>{t(`nav.${view}`)}</PageTitle>
      <p className="text-muted">{t("list.intro")}</p>

      <FilterBar>
        <Field>
          {t("list.search")}
          <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("list.searchPlaceholder")} />
        </Field>
        <Field>
          {t("list.statusFilter")}
          <Select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("list.allStatuses")}</option>
            {REQUEST_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`status.${s}`)}
              </option>
            ))}
          </Select>
        </Field>
      </FilterBar>

      {error && (
        <Alert role="alert" tone="danger">
          {error}
        </Alert>
      )}
      {rows === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("list.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("list.number")}</Th>
              <Th>{t("list.department")}</Th>
              <Th>{t("list.requester")}</Th>
              <Th>{t("list.neededBy")}</Th>
              <Th align="right">{t("list.lines")}</Th>
              <Th align="right">{t("list.amount")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <Tr key={r.id}>
                <Td>
                  <TextLink href={`/requests/${r.id}`}>
                    <strong>{r.number}</strong>
                  </TextLink>
                  <div>
                    <StatusBadge status={r.status} />
                    {r.priority !== "NORMALE" && <Badge tone="warn">{t(`priority.${r.priority}`)}</Badge>}
                  </div>
                </Td>
                <Td>
                  {r.department.name}
                  <div className="text-xs text-muted">{r.organization.code}</div>
                </Td>
                <Td>{r.requester.full_name}</Td>
                <Td>{r.needed_by ? format.dateTime(new Date(`${r.needed_by}T00:00:00`), "short") : "—"}</Td>
                <Td align="right">{r.items_count}</Td>
                <Td align="right">{format.number(r.estimated_amount, "usd")}</Td>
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
