"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { parseNumber } from "@/lib/procurement";
import { inventoryApi, type InventoryDetail as Detail } from "@/lib/stockops";
import { toDate } from "@/lib/date";
import {
  Alerts,
  Button,
  ButtonGroup,
  Card,
  Disclosure,
  Fact,
  Facts,
  Field,
  Input,
  PageTitle,
  SectionTitle,
  Table,
  Td,
  TextLink,
  Th,
  Tr,
} from "../ui";
import { useSession } from "../useSession";
import { InventoryBadge } from "./InventoryList";
import { StockNav } from "./StockNav";

type Draft = Record<number, { qty: string; reason: string }>;

/** Fiche d'inventaire : comptage, écarts valorisés, soumission et validation (US-702 à US-704). */
export function InventoryDetail({ id }: { id: number }) {
  const t = useTranslations("StockOps");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [draft, setDraft] = useState<Draft>({});
  const [comment, setComment] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  const load = (d: Detail) => {
    setDetail(d);
    setDraft(Object.fromEntries(d.lines.map((l) => [l.id, { qty: l.qty_counted === null ? "" : String(l.qty_counted), reason: l.variance_reason ?? "" }])));
  };

  useEffect(() => {
    if (!ctx) return;
    inventoryApi.get(ctx, id).then(load).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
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
  const usd = (v: number) => format.number(v, "usd");

  const run = async (action: () => Promise<Detail>, message: string) => {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      load(await action());
      setNotice(message);
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    } finally {
      setPending(false);
    }
  };
  const counts = () =>
    d.lines.map((l) => ({ line_id: l.id, qty_counted: draft[l.id]?.qty.trim() ? parseNumber(draft[l.id].qty) : null, variance_reason: draft[l.id]?.reason || null }));
  const liveVariance = (lineId: number, theoretical: number) => {
    const v = draft[lineId]?.qty.trim();
    return v ? parseNumber(v) - theoretical : null;
  };

  return (
    <>
      <StockNav user={session.user} />
      <p>
        <TextLink href="/stock/inventories">← {t("inventories.back")}</TextLink>
      </p>
      <PageTitle>
        {d.number} <InventoryBadge status={d.status} />
      </PageTitle>
      <Card as="div">
        <Facts>
          <Fact label={t("warehouse")}>{d.warehouse.code} – {d.warehouse.name}</Fact>
          <Fact label={t("inventories.type")}>{t(`inventoryType.${d.inventory_type}`)}</Fact>
          <Fact label={t("inventories.openedBy")}>{d.created_by}</Fact>
          <Fact label={t("inventories.started")}>{format.dateTime(toDate(d.started_at), "withTime")}</Fact>
          {d.validated_by && <Fact label={t("inventories.validatedBy")}>{d.validated_by}</Fact>}
          <Fact label={t("inventories.progress")}>{t("inventories.counted", { counted: d.totals.counted, lines: d.totals.lines })}</Fact>
          <Fact label={t("inventories.varianceValue")}>
            <strong className={d.totals.value < 0 ? "text-danger" : undefined}>{usd(d.totals.value)}</strong>
            <div className="text-sm text-muted">{t("inventories.absValue", { value: usd(d.totals.abs_value) })}</div>
          </Fact>
        </Facts>
        {d.warehouse_frozen && <p className="text-sm text-danger">{t("inventories.frozen")}</p>}
        {d.notes && <p className="text-sm">{d.notes}</p>}
        {d.status_reason && <p className="text-sm"><strong>{t("inventories.reason")}</strong> {d.status_reason}</p>}
      </Card>
      <Alerts error={error} notice={notice} />

      <Table>
        <thead>
          <Tr>
            <Th>{t("product")}</Th>
            <Th>{t("lot")}</Th>
            <Th align="right">{t("inventories.theoretical")}</Th>
            <Th align="right">{t("inventories.countedQty")}</Th>
            <Th align="right">{t("inventories.variance")}</Th>
            <Th>{t("inventories.varianceReason")}</Th>
          </Tr>
        </thead>
        <tbody>
          {d.lines.map((l) => {
            const variance = d.can.count ? liveVariance(l.id, l.qty_theoretical) : l.variance;
            return (
              <Tr key={l.id}>
                <Td>
                  {l.product.code}
                  <div className="text-xs text-muted">{l.product.name}</div>
                </Td>
                <Td>
                  {l.lot_number}
                  {l.expiry_date && <div className="text-xs text-muted">{format.dateTime(toDate(l.expiry_date), "short")}</div>}
                </Td>
                <Td align="right">{qty(l.qty_theoretical)} {l.product.unit_code}</Td>
                <Td align="right">
                  {d.can.count ? (
                    <Input className="ml-auto w-24 text-right" inputMode="decimal" aria-label={t("inventories.countOf", { product: l.product.code, lot: l.lot_number })} value={draft[l.id]?.qty ?? ""}
                      onChange={(e) => setDraft((x) => ({ ...x, [l.id]: { ...x[l.id], qty: e.target.value } }))} />
                  ) : l.qty_counted === null ? "—" : qty(l.qty_counted)}
                </Td>
                <Td align="right" className={variance ? "text-danger" : undefined}>
                  {variance === null ? "—" : variance === 0 ? "0" : `${variance > 0 ? "+" : ""}${qty(variance)}`}
                  {!d.can.count && l.variance_value ? <div className="text-xs text-muted">{usd(l.variance_value)}</div> : null}
                </Td>
                <Td>
                  {d.can.count ? (
                    <Input className="min-w-36" aria-label={t("inventories.reasonOf", { product: l.product.code, lot: l.lot_number })} value={draft[l.id]?.reason ?? ""}
                      required={!!variance} onChange={(e) => setDraft((x) => ({ ...x, [l.id]: { ...x[l.id], reason: e.target.value } }))} />
                  ) : (l.variance_reason ?? "")}
                </Td>
              </Tr>
            );
          })}
        </tbody>
      </Table>

      {(d.can.count || d.can.cancel) && (
        <ButtonGroup>
          {d.can.count && (
            <Button type="button" variant="secondary" disabled={pending} onClick={() => void run(() => inventoryApi.count(session, d.id, counts()), t("inventories.saved"))}>
              {t("inventories.save")}
            </Button>
          )}
          {d.can.submit && (
            <Button type="button" disabled={pending}
              onClick={() => void run(async () => { await inventoryApi.count(session, d.id, counts()); return inventoryApi.submit(session, d.id); }, t("inventories.submitted"))}>
              {t("inventories.submit")}
            </Button>
          )}
        </ButtonGroup>
      )}

      {d.validation_blocked && <Card as="p" className="text-sm">{t("inventories.sod")}</Card>}
      {d.can.validate && (
        <Card>
          <SectionTitle>{t("inventories.validateTitle")}</SectionTitle>
          <p className="text-sm text-muted">
            {t("inventories.validateIntro")}{" "}
            {d.totals.abs_value > d.finance_threshold && !d.can.finance && t("inventories.financeNeeded", { threshold: usd(d.finance_threshold) })}
          </p>
          <Field>
            {t("comment")}
            <Input value={comment} onChange={(e) => setComment(e.target.value)} maxLength={1000} />
          </Field>
          <ButtonGroup>
            <Button type="button" disabled={pending} onClick={() => void run(() => inventoryApi.validate(session, d.id, "APPROUVE", comment || undefined), t("inventories.validated"))}>
              {t("inventories.approve")}
            </Button>
            <Button type="button" variant="secondary" disabled={pending || comment.trim().length < 3}
              onClick={() => void run(() => inventoryApi.validate(session, d.id, "RENVOYE", comment), t("inventories.returned"))}>
              {t("inventories.recount")}
            </Button>
          </ButtonGroup>
        </Card>
      )}
      {d.can.cancel && (
        <Disclosure title={t("inventories.cancel")}>
          <Field>
            {t("reason")}
            <Input value={comment} onChange={(e) => setComment(e.target.value)} maxLength={1000} />
          </Field>
          <Button type="button" variant="danger" disabled={pending || comment.trim().length < 3}
            onClick={() => void run(() => inventoryApi.cancel(session, d.id, comment), t("inventories.cancelled"))}>
            {t("inventories.cancelSubmit")}
          </Button>
        </Disclosure>
      )}
    </>
  );
}
