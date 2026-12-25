"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { TRANSFER_VIEWS, transferApi, type TransferStatus, type TransferSummary, type TransferView } from "@/lib/stockops";
import { toDate } from "@/lib/date";
import { Alerts, Badge, Button, ButtonLink, FilterBar, PageTitle, Table, Td, TextLink, Th, type Tone, Tr } from "../ui";
import { useSession } from "../useSession";
import { StockNav } from "./StockNav";

const tone: Partial<Record<TransferStatus, Tone>> = { A_VALIDER: "warn", EXPEDIE: "warn", RECU: "ok", RECU_AVEC_ECART: "danger" };

export function TransferBadge({ status }: { status: TransferStatus }) {
  const t = useTranslations("StockOps.transferStatus");
  return <Badge tone={tone[status]}>{t(status)}</Badge>;
}

/** Transferts entre entrepôts : sortants, à réceptionner, à valider, en retard (US-604). */
export function TransferList({ initialView = "all" }: { initialView?: TransferView }) {
  const t = useTranslations("StockOps");
  const format = useFormatter();
  const ctx = useSession();
  const [view, setView] = useState<TransferView>(initialView);
  const [rows, setRows] = useState<TransferSummary[] | null>(null);
  const [canCreate, setCanCreate] = useState(false);
  const [lateDays, setLateDays] = useState(5);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    setRows(null);
    transferApi
      .list(ctx, { view })
      .then((r) => {
        setRows(r.data);
        setCanCreate(r.can.create);
        setLateDays(r.late_days);
      })
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, view, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;

  return (
    <>
      <StockNav user={ctx.user} />
      <PageTitle>{t("transfers.title")}</PageTitle>
      <p className="text-muted">{t("transfers.intro")}</p>
      {canCreate && (
        <p>
          <ButtonLink href="/stock/transfers/new">
            {t("transfers.new")}
          </ButtonLink>
        </p>
      )}
      <FilterBar role="group" aria-label={t("transfers.views")}>
        {TRANSFER_VIEWS.map((v) => (
          <Button key={v} type="button" variant={view === v ? "primary" : "secondary"} aria-pressed={view === v} onClick={() => setView(v)}>
            {v === "late" ? t("transfers.view.late", { days: lateDays }) : t(`transfers.view.${v}`)}
          </Button>
        ))}
      </FilterBar>
      <Alerts error={error} />
      {rows === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("transfers.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("transfers.number")}</Th>
              <Th>{t("status")}</Th>
              <Th>{t("transfers.from")}</Th>
              <Th>{t("transfers.to")}</Th>
              <Th align="right">{t("transfers.lines")}</Th>
              <Th>{t("transfers.shipped")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <Tr key={r.id}>
                <Td>
                  <TextLink href={`/stock/transfers/${r.id}`}>{r.number}</TextLink>
                  <div className="text-xs text-muted">{r.created_by}</div>
                </Td>
                <Td>
                  <TransferBadge status={r.status} /> {r.late && <Badge tone="danger">{t("transfers.lateBadge")}</Badge>}
                </Td>
                <Td>{r.source.organization_code} · {r.source.code}</Td>
                <Td>{r.destination.organization_code} · {r.destination.code}</Td>
                <Td align="right">{r.lines_count}</Td>
                <Td>{r.shipped_at ? format.dateTime(toDate(r.shipped_at), "short") : "—"}</Td>
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
    </>
  );
}
