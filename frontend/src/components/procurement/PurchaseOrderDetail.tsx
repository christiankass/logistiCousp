"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { parseNumber, procurementApi, type DeliveryLine, type PurchaseOrderDetail as Detail } from "@/lib/procurement";
import {
  Alert,
  Badge,
  Button,
  ButtonGroup,
  Card,
  Facts,
  Field,
  Fieldset,
  FormGrid,
  Input,
  Legend,
  List,
  PageTitle,
  SectionTitle,
  Table,
  Td,
  TextLink,
  Th,
  Tr,
} from "../ui";
import { useSession, type SessionContext } from "../useSession";
import { ProcurementNav } from "./ProcurementNav";
import { Fact } from "./PurchaseRequestDetail";
import { PurchaseOrderBadge } from "./StatusBadges";

type Run = (action: () => Promise<Detail>) => Promise<boolean>;

/** Fiche d'un bon de commande : lignes, validation, envoi, réceptions et entrée en stock. */
export function PurchaseOrderDetail({ id }: { id: number }) {
  const t = useTranslations("Procurement");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    procurementApi.order(ctx, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, id, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;

  const run: Run = async (action) => {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      const updated = await action();
      setDetail(updated);
      setNotice(t("detail.saved", { number: updated.number, status: t(`orderStatus.${updated.status}`) }));
      return true;
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
      return false;
    } finally {
      setPending(false);
    }
  };

  if (detail === null) {
    return (
      <>
        <ProcurementNav user={session.user} current={null} />
        {error ? <Alert role="alert" tone="danger">{error}</Alert> : <p className="text-muted">{t("loading")}</p>}
      </>
    );
  }

  const d = detail;
  const money = (n: number) => format.number(n, { style: "currency", currency: d.currency });
  const qty = (n: number) => format.number(n, "quantity");
  const date = (v: string | null) => (v ? format.dateTime(new Date(v.length === 10 ? `${v}T00:00:00` : v), "short") : "—");

  return (
    <>
      <ProcurementNav user={session.user} current={null} />
      <p>
        <TextLink href="/procurement/orders">← {t("po.back")}</TextLink>
      </p>
      <PageTitle>
        {d.number} <PurchaseOrderBadge status={d.status} />
      </PageTitle>

      <Card as="div">
        <Facts>
          <Fact label={t("po.supplier")}>{d.supplier.name}</Fact>
          <Fact label={t("po.warehouse")}>
            {d.delivery_warehouse.code} – {d.delivery_warehouse.name}
          </Fact>
          <Fact label={t("po.total")}>{money(d.total_amount)}</Fact>
          <Fact label={t("po.expected")}>{date(d.expected_date)}</Fact>
          {d.purchase_request && (
            <Fact label={t("po.request")}>
              <TextLink href={`/procurement/${d.purchase_request.id}`}>{d.purchase_request.number}</TextLink>
            </Fact>
          )}
          <Fact label={t("po.createdBy")}>{d.created_by.full_name}</Fact>
          {d.validated_by && <Fact label={t("po.validatedBy")}>{d.validated_by.full_name}</Fact>}
          {d.sent_at && <Fact label={t("po.sentAt")}>{date(d.sent_at)}</Fact>}
          {d.status_reason && <Fact label={t("po.reason")}>{d.status_reason}</Fact>}
        </Facts>
      </Card>

      {notice && (
        <Alert tone="success" role="status">
          {notice}
        </Alert>
      )}
      {error && (
        <Alert role="alert" tone="danger">
          {error}
        </Alert>
      )}

      <OrderActions detail={d} ctx={session} run={run} pending={pending} />

      <SectionTitle>{t("detail.items")}</SectionTitle>
      <Table>
        <thead>
          <Tr>
            <Th>{t("detail.product")}</Th>
            <Th align="right">{t("po.ordered")}</Th>
            <Th align="right">{t("po.received")}</Th>
            <Th align="right">{t("po.remaining")}</Th>
            <Th align="right">{t("detail.unitPrice")}</Th>
          </Tr>
        </thead>
        <tbody>
          {d.items.map((i) => (
            <Tr key={i.id}>
              <Td>
                <strong>{i.product.name}</strong>
                <div className="text-xs text-muted">
                  {i.product.code} · {i.product.unit_code}
                </div>
              </Td>
              <Td align="right">{qty(i.qty_ordered)}</Td>
              <Td align="right">{qty(i.qty_received)}</Td>
              <Td align="right">{qty(i.qty_remaining)}</Td>
              <Td align="right">{money(i.unit_price)}</Td>
            </Tr>
          ))}
        </tbody>
      </Table>

      {d.can.receive && <ReceiptForm detail={d} ctx={session} run={run} pending={pending} />}

      <SectionTitle>{t("po.deliveries")}</SectionTitle>
      {d.deliveries.length === 0 ? (
        <p className="text-muted">{t("po.noDelivery")}</p>
      ) : (
        <List>
          {d.deliveries.map((dl) => (
            <li key={dl.id}>
              <strong>{dl.number}</strong> · {format.dateTime(new Date(dl.received_at), "withTime")} · {t("detail.by", { name: dl.received_by_name })}
              {dl.supplier_delivery_note && ` · ${t("po.noteIs", { note: dl.supplier_delivery_note })}`}
              <List>
                {dl.lines.map((l, n) => (
                  <li key={n} className="text-sm">
                    {t("po.deliveredLine", {
                      product: l.product_code,
                      qty: qty(l.quantity),
                      lot: l.lot_number === "SANS-LOT" ? t("po.noLot") : l.lot_number,
                    })}
                    {l.lot_status === "QUARANTAINE" && <Badge tone="warn">{t("po.quarantine")}</Badge>}
                    {l.qty_rejected > 0 && ` · ${t("po.rejectedLine", { qty: qty(l.qty_rejected), reason: l.rejection_reason ?? "" })}`}
                  </li>
                ))}
              </List>
            </li>
          ))}
        </List>
      )}
    </>
  );
}

type ActionProps = { detail: Detail; ctx: SessionContext; run: Run; pending: boolean };

function OrderActions({ detail: d, ctx, run, pending }: ActionProps) {
  const t = useTranslations("Procurement");
  const [comment, setComment] = useState("");
  const [reason, setReason] = useState("");
  if (!d.can.validate && !d.can.send && !d.can.cancel && !d.can.close) return null;

  return (
    <Card>
      <SectionTitle>{t("actions.title")}</SectionTitle>
      {d.can.validate && (
        <FormGrid as="div">
          <p className="col-span-full text-muted">{t("po.validateIntro")}</p>
          <Field className="col-span-full">
            {t("decide.comment")}
            <Input value={comment} onChange={(e) => setComment(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="button" disabled={pending} onClick={() => run(() => procurementApi.approveOrder(ctx, d.id, "APPROUVE", comment.trim() || undefined))}>
              {t("po.validate")}
            </Button>
            <Button
              type="button"
              variant="secondary"
              disabled={pending || comment.trim().length < 3}
              onClick={() => run(() => procurementApi.approveOrder(ctx, d.id, "REJETE", comment.trim()))}
            >
              {t("decide.reject")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
      {d.can.send && (
        <ButtonGroup>
          <Button type="button" disabled={pending} onClick={() => run(() => procurementApi.sendOrder(ctx, d.id))}>
            {t("po.send")}
          </Button>
        </ButtonGroup>
      )}
      {(d.can.cancel || d.can.close) && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => (d.can.cancel ? procurementApi.cancelOrder(ctx, d.id, reason.trim()) : procurementApi.closeOrder(ctx, d.id, reason.trim())));
          }}
        >
          <Field className="col-span-full">
            {d.can.cancel ? t("actions.cancelReason") : t("po.closeReason")}
            <Input required minLength={3} value={reason} onChange={(e) => setReason(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" variant="secondary" disabled={pending || reason.trim().length < 3}>
              {d.can.cancel ? t("po.cancel") : t("po.close")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
    </Card>
  );
}

type Entry = { qty: string; rejected: string; reason: string; lot: string; expiry: string };

/**
 * Réception d'une livraison : quantité acceptée (au plus le reste à recevoir,
 * RG-31), quantité refusée avec son motif, lot et péremption pour les
 * produits suivis par lot. Les quantités acceptées entrent en stock.
 */
function ReceiptForm({ detail: d, ctx, run, pending }: ActionProps) {
  const t = useTranslations("Procurement");
  const open = d.items.filter((i) => i.qty_remaining > 0);
  const [note, setNote] = useState("");
  const [entries, setEntries] = useState<Record<number, Entry>>(
    Object.fromEntries(open.map((i) => [i.id, { qty: String(i.qty_remaining), rejected: "", reason: "", lot: "", expiry: "" }])),
  );
  const set = (itemId: number, patch: Partial<Entry>) => setEntries((all) => ({ ...all, [itemId]: { ...all[itemId], ...patch } }));

  return (
    <FormGrid
      card
      onSubmit={async (e) => {
        e.preventDefault();
        const lines: DeliveryLine[] = open
          .map((i) => ({ i, e: entries[i.id] }))
          .filter(({ e }) => parseNumber(e.qty) > 0)
          .map(({ i, e }) => ({
            purchase_order_item_id: i.id,
            quantity: parseNumber(e.qty),
            qty_rejected: e.rejected.trim() === "" ? undefined : parseNumber(e.rejected),
            rejection_reason: e.reason.trim() || undefined,
            lot_number: i.product.is_lot_tracked ? e.lot.trim() || undefined : undefined,
            expiry_date: i.product.is_lot_tracked ? e.expiry || undefined : undefined,
          }));
        const ok = await run(() => procurementApi.receive(ctx, { purchase_order_id: d.id, supplier_delivery_note: note.trim() || undefined, lines }));
        if (ok) setNote("");
      }}
    >
      <SectionTitle className="col-span-full">{t("receipt.title")}</SectionTitle>
      <p className="col-span-full text-muted">{t("receipt.intro")}</p>
      <Field className="col-span-full">
        {t("receipt.note")}
        <Input value={note} onChange={(e) => setNote(e.target.value)} />
      </Field>
      {open.map((i) => {
        const e = entries[i.id];
        const rejected = e.rejected.trim() !== "" && parseNumber(e.rejected) > 0;
        return (
          <Fieldset key={i.id} layout="line">
            <Legend>
              {i.product.name} <span className="text-sm text-muted">({t("receipt.remaining", { qty: i.qty_remaining })})</span>
            </Legend>
            <Field className="basis-40">
              {t("receipt.accepted")}
              <Input inputMode="decimal" aria-label={`${t("receipt.accepted")} ${i.product.code}`} value={e.qty} onChange={(ev) => set(i.id, { qty: ev.target.value })} />
            </Field>
            <Field className="basis-40">
              {t("receipt.rejected")}
              <Input inputMode="decimal" aria-label={`${t("receipt.rejected")} ${i.product.code}`} value={e.rejected} onChange={(ev) => set(i.id, { rejected: ev.target.value })} />
            </Field>
            {rejected && (
              <Field className="grow basis-64">
                {t("receipt.rejectionReason")}
                <Input required minLength={3} value={e.reason} onChange={(ev) => set(i.id, { reason: ev.target.value })} />
              </Field>
            )}
            {i.product.is_lot_tracked && (
              <>
                <Field className="basis-40">
                  {t("receipt.lot")}
                  <Input required aria-label={`${t("receipt.lot")} ${i.product.code}`} value={e.lot} onChange={(ev) => set(i.id, { lot: ev.target.value })} />
                </Field>
                <Field className="basis-40">
                  {t("receipt.expiry")}
                  <Input type="date" required={i.product.is_perishable} value={e.expiry} onChange={(ev) => set(i.id, { expiry: ev.target.value })} />
                </Field>
              </>
            )}
            {i.product.requires_qc && <p className="text-sm text-muted">{t("receipt.qc")}</p>}
          </Fieldset>
        );
      })}
      <ButtonGroup className="col-span-full">
        <Button type="submit" disabled={pending}>
          {t("receipt.submit")}
        </Button>
      </ButtonGroup>
    </FormGrid>
  );
}
