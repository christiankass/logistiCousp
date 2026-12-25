"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { PURCHASE_ORDER_STATUSES, procurementApi, type PurchaseOrderSummary, type PurchaseOrderView } from "@/lib/procurement";
import { Alert, Button, Field, FilterBar, Input, PageTitle, Select, Table, Td, TextLink, Th, Tr } from "../ui";
import { useSession } from "../useSession";
import { ProcurementNav } from "./ProcurementNav";
import { PurchaseOrderBadge } from "./StatusBadges";

/** Bons de commande : tous, à valider, à réceptionner. */
export function PurchaseOrderList({ view }: { view: PurchaseOrderView }) {
  const t = useTranslations("Procurement");
  const format = useFormatter();
  const ctx = useSession();
  const [status, setStatus] = useState("");
  const [q, setQ] = useState("");
  const [rows, setRows] = useState<PurchaseOrderSummary[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    const timer = setTimeout(() => {
      procurementApi
        .orders(ctx, { view, status, q: q.trim() })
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
    const r = await procurementApi.orders(session, { view, status, q: q.trim(), cursor });
    setRows((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  return (
    <>
      <ProcurementNav user={session.user} current={view === "all" ? "orders" : view} />
      <PageTitle>{t(`orderViews.${view}`)}</PageTitle>
      <p className="text-muted">{t(`orderViewIntro.${view}`)}</p>

      <FilterBar>
        <Field>
          {t("list.search")}
          <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("list.searchOrders")} />
        </Field>
        <Field>
          {t("list.statusFilter")}
          <Select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("list.allStatuses")}</option>
            {PURCHASE_ORDER_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`orderStatus.${s}`)}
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
        <p className="text-muted">{t("list.emptyOrders")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("list.number")}</Th>
              <Th>{t("list.supplier")}</Th>
              <Th>{t("list.warehouse")}</Th>
              <Th>{t("list.expected")}</Th>
              <Th align="right">{t("list.total")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <Tr key={r.id}>
                <Td>
                  <TextLink href={`/procurement/orders/${r.id}`}>
                    <strong>{r.number}</strong>
                  </TextLink>
                  <div>
                    <PurchaseOrderBadge status={r.status} />
                  </div>
                </Td>
                <Td>{r.supplier.name}</Td>
                <Td>
                  {r.delivery_warehouse.code}
                  <div className="text-xs text-muted">{r.organization.code}</div>
                </Td>
                <Td>{r.expected_date ? format.dateTime(new Date(`${r.expected_date}T00:00:00`), "short") : "—"}</Td>
                <Td align="right">{format.number(r.total_amount, { style: "currency", currency: r.currency })}</Td>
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
