"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { parseNumber } from "@/lib/procurement";
import { transferApi, type TransferDetail as Detail } from "@/lib/stockops";
import { toDate } from "@/lib/date";
import { Alerts, Badge, Button, ButtonGroup, Card, Fact, Facts, Field, Input, PageTitle, Table, Td, TextLink, Th, Tr } from "../ui";
import { useSession } from "../useSession";
import { StockNav } from "./StockNav";
import { TransferBadge } from "./TransferList";

/** Fiche de transfert : validation, expédition, réception avec écarts (US-601 à US-603). */
export function TransferDetail({ id }: { id: number }) {
  const t = useTranslations("StockOps");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [received, setReceived] = useState<Record<number, { qty: string; reason: string }>>({});
  const [comment, setComment] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  const load = (d: Detail) => {
    setDetail(d);
    setReceived(Object.fromEntries(d.lines.map((l) => [l.id, { qty: String(l.qty_received ?? l.qty_shipped), reason: l.discrepancy_reason ?? "" }])));
  };

  useEffect(() => {
    if (!ctx) return;
    transferApi.get(ctx, id).then(load).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, id, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;
  if (detail === null) {
    return (
      <>
        <StockNav user={session.user} />
        {error ? <Alerts error={error} /> : <p className="text-muted">{t("loading")}</p>}
      </>
    );
  }
  const d = detail;
  const qty = (v: number) => format.number(v, "quantity");
  const when = (v: string | null) => (v ? format.dateTime(toDate(v), "withTime") : "—");

  const run = async (action: () => Promise<Detail>, message: string) => {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      load(await action());
      setNotice(message);
      setComment("");
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    } finally {
      setPending(false);
    }
  };
  const gap = (lineId: number, shipped: number) => {
    const v = received[lineId]?.qty.trim();
    return v ? parseNumber(v) - shipped : 0;
  };

  return (
    <>
      <StockNav user={session.user} />
      <p>
        <TextLink href="/stock/transfers">← {t("transfers.back")}</TextLink>
      </p>
      <PageTitle>
        {d.number} <TransferBadge status={d.status} /> {d.late && <Badge tone="danger">{t("transfers.lateBadge")}</Badge>}
      </PageTitle>
      <Card as="div">
        <Facts>
          <Fact label={t("transfers.from")}>{d.source.organization_code} · {d.source.code} – {d.source.name}</Fact>
          <Fact label={t("transfers.to")}>{d.destination.organization_code} · {d.destination.code} – {d.destination.name}</Fact>
          <Fact label={t("transfers.createdBy")}>{d.created_by}</Fact>
          {d.validated_by && <Fact label={t("transfers.validatedBy")}>{d.validated_by}</Fact>}
          <Fact label={t("transfers.shipped")}>{when(d.shipped_at)}{d.shipped_by && <div className="text-sm text-muted">{d.shipped_by}</div>}</Fact>
          <Fact label={t("transfers.received")}>{when(d.received_at)}{d.received_by && <div className="text-sm text-muted">{d.received_by}</div>}</Fact>
        </Facts>
        {d.notes && <p className="text-sm">{d.notes}</p>}
        {d.status_reason && <p className="text-sm"><strong>{t("reason")}</strong> {d.status_reason}</p>}
      </Card>
      <Alerts error={error} notice={notice} />

      <Table>
        <thead>
          <Tr>
            <Th>{t("product")}</Th>
            <Th>{t("lot")}</Th>
            <Th align="right">{t("transfers.qtyShipped")}</Th>
            <Th align="right">{t("transfers.qtyReceived")}</Th>
            <Th>{t("transfers.discrepancy")}</Th>
          </Tr>
        </thead>
        <tbody>
          {d.lines.map((l) => (
            <Tr key={l.id}>
              <Td>
                {l.product.code}
                <div className="text-xs text-muted">{l.product.name}</div>
              </Td>
              <Td>
                {l.lot_number}
                {l.expiry_date && <div className="text-xs text-muted">{format.dateTime(toDate(l.expiry_date), "short")}</div>}
              </Td>
              <Td align="right">{qty(l.qty_shipped)} {l.product.unit_code}</Td>
              <Td align="right">
                {d.can.receive ? (
                  <Input className="ml-auto w-24 text-right" inputMode="decimal" aria-label={t("transfers.receivedOf", { product: l.product.code, lot: l.lot_number })} value={received[l.id]?.qty ?? ""}
                    onChange={(e) => setReceived((x) => ({ ...x, [l.id]: { ...x[l.id], qty: e.target.value } }))} />
                ) : l.qty_received === null ? "—" : (
                  <span className={l.qty_received !== l.qty_shipped ? "text-danger" : undefined}>{qty(l.qty_received)}</span>
                )}
              </Td>
              <Td>
                {d.can.receive ? (
                  gap(l.id, l.qty_shipped) !== 0 && (
                    <Input className="min-w-36" aria-label={t("transfers.reasonOf", { product: l.product.code, lot: l.lot_number })} required value={received[l.id]?.reason ?? ""}
                      placeholder={t("transfers.reasonPlaceholder")} onChange={(e) => setReceived((x) => ({ ...x, [l.id]: { ...x[l.id], reason: e.target.value } }))} />
                  )
                ) : (l.discrepancy_reason ?? "")}
              </Td>
            </Tr>
          ))}
        </tbody>
      </Table>

      {d.validation_blocked && <Card as="p" className="text-sm">{t("transfers.sod")}</Card>}
      <ButtonGroup>
        {d.can.submit && (
          <Button type="button" disabled={pending} onClick={() => void run(() => transferApi.submit(session, d.id), t("transfers.submitted"))}>
            {t("transfers.submitForValidation")}
          </Button>
        )}
        {d.can.ship && (
          <Button type="button" disabled={pending} onClick={() => void run(() => transferApi.ship(session, d.id), t("transfers.shippedNotice"))}>
            {t("transfers.ship")}
          </Button>
        )}
        {d.can.receive && (
          <Button type="button" disabled={pending} onClick={() => void run(() => transferApi.receive(session, d.id, d.lines.map((l) => ({
            line_id: l.id, qty_received: parseNumber(received[l.id]?.qty || "0"), discrepancy_reason: received[l.id]?.reason || undefined,
          }))), t("transfers.receivedNotice"))}>
            {t("transfers.receive")}
          </Button>
        )}
      </ButtonGroup>
      {(d.can.validate || d.can.cancel) && (
        <Card>
          <Field>
            {t("comment")}
            <Input value={comment} onChange={(e) => setComment(e.target.value)} maxLength={1000} />
          </Field>
          <ButtonGroup>
            {d.can.validate && (
              <>
                <Button type="button" disabled={pending} onClick={() => void run(() => transferApi.validate(session, d.id, "APPROUVE", comment || undefined), t("transfers.validated"))}>
                  {t("transfers.approve")}
                </Button>
                <Button type="button" variant="secondary" disabled={pending || comment.trim().length < 3}
                  onClick={() => void run(() => transferApi.validate(session, d.id, "REJETE", comment), t("transfers.rejected"))}>
                  {t("transfers.reject")}
                </Button>
              </>
            )}
            {d.can.cancel && (
              <Button type="button" variant="danger" disabled={pending || comment.trim().length < 3}
                onClick={() => void run(() => transferApi.cancel(session, d.id, comment), t("transfers.cancelled"))}>
                {t("transfers.cancel")}
              </Button>
            )}
          </ButtonGroup>
        </Card>
      )}
    </>
  );
}
