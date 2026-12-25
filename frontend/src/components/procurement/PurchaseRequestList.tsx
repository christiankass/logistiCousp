"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { PURCHASE_REQUEST_STATUSES, procurementApi, type PurchaseRequestSummary, type PurchaseRequestView } from "@/lib/procurement";
import { Alert, Button, Field, FilterBar, Input, PageTitle, Select, Table, Td, TextLink, Th, Tr } from "../ui";
import { useSession } from "../useSession";
import { ProcurementNav } from "./ProcurementNav";
import { PurchaseRequestBadge } from "./StatusBadges";

/** Demandes d'achat visibles : toutes, brouillons à reprendre, à valider, à commander. */
export function PurchaseRequestList({ view }: { view: PurchaseRequestView }) {
  const t = useTranslations("Procurement");
  const format = useFormatter();
  const ctx = useSession();
  const [status, setStatus] = useState("");
  const [q, setQ] = useState("");
  const [rows, setRows] = useState<PurchaseRequestSummary[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    const timer = setTimeout(() => {
      procurementApi
        .requests(ctx, { view, status, q: q.trim() })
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
    const r = await procurementApi.requests(session, { view, status, q: q.trim(), cursor });
    setRows((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  return (
    <>
      <ProcurementNav user={session.user} current={view === "all" ? "requests" : view} />
      <PageTitle>{t(`requestViews.${view}`)}</PageTitle>
      <p className="text-muted">{t(`requestViewIntro.${view}`)}</p>

      <FilterBar>
        <Field>
          {t("list.search")}
          <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("list.searchRequests")} />
        </Field>
        <Field>
          {t("list.statusFilter")}
          <Select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("list.allStatuses")}</option>
            {PURCHASE_REQUEST_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`requestStatus.${s}`)}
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
              <Th>{t("list.origin")}</Th>
              <Th>{t("list.createdBy")}</Th>
              <Th align="right">{t("list.lines")}</Th>
              <Th align="right">{t("list.quotations")}</Th>
              <Th align="right">{t("list.estimated")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <Tr key={r.id}>
                <Td>
                  <TextLink href={`/procurement/${r.id}`}>
                    <strong>{r.number}</strong>
                  </TextLink>
                  <div>
                    <PurchaseRequestBadge status={r.status} />
                  </div>
                </Td>
                <Td>
                  {r.origin_request ? (
                    <TextLink href={`/requests/${r.origin_request.id}`}>{t("list.fromRequest", { number: r.origin_request.number })}</TextLink>
                  ) : (
                    (r.department?.name ?? t("list.direct"))
                  )}
                  <div className="text-xs text-muted">{r.organization.code}</div>
                </Td>
                <Td>{r.created_by.full_name}</Td>
                <Td align="right">{r.items_count}</Td>
                <Td align="right">{r.quotations_count}</Td>
                <Td align="right">{format.number(r.estimated_amount, { style: "currency", currency: r.currency })}</Td>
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
