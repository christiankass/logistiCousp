"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useCallback, useEffect, useState, type ReactNode } from "react";
import { ApiError } from "@/lib/auth";
import { requestsApi, type Availability, type HistoryEvent, type RequestDetail as Detail } from "@/lib/requests";
import {
  Alert,
  Badge,
  Button,
  ButtonGroup,
  ButtonLink,
  Card,
  Checkbox,
  CheckField,
  Facts,
  Field,
  Fieldset,
  FormGrid,
  Input,
  Legend,
  List,
  PageTitle,
  SectionTitle,
  Select,
  SubTitle,
  Table,
  Td,
  TextLink,
  Th,
  Tr,
} from "../ui";
import { useSession, type SessionContext } from "../useSession";
import { RequestNav } from "./RequestNav";
import { StatusBadge } from "./StatusBadge";

type Run = (action: () => Promise<Detail>) => Promise<boolean>;

/** Fiche d'une demande : lignes, réservations, expéditions, historique et actions permises. */
export function RequestDetail({ id }: { id: number }) {
  const t = useTranslations("Requests");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [history, setHistory] = useState<HistoryEvent[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  const load = useCallback(
    (session: SessionContext) => {
      requestsApi.show(session, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
      requestsApi.history(session, id).then(setHistory).catch(() => setHistory([]));
    },
    [id, t],
  );

  useEffect(() => {
    if (ctx) load(ctx);
  }, [ctx, load]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;

  const run: Run = async (action) => {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      const updated = await action();
      setDetail(updated);
      setNotice(t("detail.saved", { number: updated.number, status: t(`status.${updated.status}`) }));
      requestsApi.history(session, id).then(setHistory).catch(() => undefined);
      return true;
    } catch (e) {
      setError(
        e instanceof ApiError ? (e.code === "STOCK_CHANGED" ? t("decide.proposalUpdated") : e.userMessage) : t("networkError"),
      );
      if (e instanceof ApiError && (e.code === "VERSION" || e.code === "STOCK_CHANGED")) load(session);
      return false;
    } finally {
      setPending(false);
    }
  };

  if (detail === null) {
    return (
      <>
        <RequestNav user={session.user} current={null} />
        {error ? <Alert role="alert" tone="danger">{error}</Alert> : <p className="text-muted">{t("loading")}</p>}
      </>
    );
  }

  const d = detail;
  const date = (value: string | null) => (value ? format.dateTime(new Date(`${value}T00:00:00`), "short") : "—");
  const qty = (n: number | null) => (n === null ? "—" : format.number(n, "quantity"));

  return (
    <>
      <RequestNav user={session.user} current={null} />
      <p>
        <TextLink href="/requests">← {t("detail.back")}</TextLink>
      </p>
      <PageTitle>
        {d.number} <StatusBadge status={d.status} />
        {d.priority !== "NORMALE" && <Badge tone="warn">{t(`priority.${d.priority}`)}</Badge>}
      </PageTitle>
      {d.current_step && (
        <p className="text-muted">{t("detail.step", { order: d.current_step.order, count: d.current_step.count, role: d.current_step.role.name })}</p>
      )}

      <Card as="div">
        <Facts>
          <Fact label={t("detail.requester")}>{d.requester.full_name}</Fact>
          <Fact label={t("detail.department")}>
            {d.department.name} ({d.organization.code})
          </Fact>
          <Fact label={t("detail.site")}>{d.destination_site.name}</Fact>
          <Fact label={t("detail.warehouse")}>{d.preferred_warehouse ? `${d.preferred_warehouse.code} – ${d.preferred_warehouse.name}` : "—"}</Fact>
          <Fact label={t("detail.neededBy")}>{date(d.needed_by)}</Fact>
          <Fact label={t("detail.amount")}>{format.number(d.estimated_amount, "usd")}</Fact>
          {d.justification && <Fact label={t("detail.justification")}>{d.justification}</Fact>}
          {d.allow_partial && <Fact label={t("detail.partial")}>✓</Fact>}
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

      <Actions detail={d} ctx={session} run={run} pending={pending} />

      <SectionTitle>{t("detail.items")}</SectionTitle>
      <Table>
        <thead>
          <Tr>
            <Th>{t("detail.product")}</Th>
            <Th align="right">{t("detail.requested")}</Th>
            <Th align="right">{t("detail.approved")}</Th>
            <Th align="right">{t("detail.reserved")}</Th>
            <Th align="right">{t("detail.shipped")}</Th>
            <Th align="right">{t("detail.received")}</Th>
            <Th>{t("detail.source")}</Th>
          </Tr>
        </thead>
        <tbody>
          {d.items.map((i) => (
            <Tr key={i.id}>
              <Td>
                <strong>{i.product.name}</strong>
                <div className="text-xs text-muted">
                  {i.product.code} · {i.product.unit_code}
                  {i.comment && ` · ${i.comment}`}
                </div>
                {i.reservations.filter((r) => r.status === "ACTIVE").map((r) => (
                  <div key={`${r.lot_number}-${r.expires_at}`} className="text-xs text-muted">
                    {t("detail.reservedLot", {
                      lot: r.lot_number === "SANS-LOT" ? t("detail.noLot") : r.lot_number,
                      expiry: r.expiry_date ? date(r.expiry_date) : t("detail.noExpiry"),
                      qty: qty(r.quantity),
                    })}
                    {r.expires_at && ` · ${t("detail.reservedUntil", { date: format.dateTime(new Date(r.expires_at), "withTime") })}`}
                  </div>
                ))}
              </Td>
              <Td align="right">{qty(i.qty_requested)}</Td>
              <Td align="right">{qty(i.qty_approved)}</Td>
              <Td align="right">{qty(i.qty_reserved)}</Td>
              <Td align="right">{qty(i.qty_shipped)}</Td>
              <Td align="right">{qty(i.qty_received)}</Td>
              <Td>{i.source_warehouse?.code ?? "—"}</Td>
            </Tr>
          ))}
        </tbody>
      </Table>

      {d.shipments.length > 0 && (
        <>
          <SectionTitle>{t("detail.shipments")}</SectionTitle>
          <List>
            {d.shipments.map((s) => (
              <li key={s.id}>
                <strong>{s.number}</strong> · {t(`shipmentStatus.${s.status}` as "shipmentStatus.LIVREE")}
                {s.carrier && ` · ${t("detail.carrierIs", { name: s.carrier })}`}
                {s.waybill_number && ` · ${t("detail.waybillIs", { number: s.waybill_number })}`}
                {s.dispatched_at && ` · ${format.dateTime(new Date(s.dispatched_at), "withTime")}`}
              </li>
            ))}
          </List>
        </>
      )}

      <SectionTitle>{t("detail.history")}</SectionTitle>
      {history.length === 0 ? (
        <p className="text-muted">{t("detail.noHistory")}</p>
      ) : (
        <List ordered>
          {history.map((e, n) => (
            <li key={n}>
              <span className="text-sm text-muted">{format.dateTime(new Date(e.at), "withTime")}</span>{" "}
              {e.kind === "DECISION" && e.decision && e.step ? (
                <strong>
                  {t(`decision.${e.decision}`)} – {t("detail.stepN", { order: e.step.order, role: e.step.role.name })}
                </strong>
              ) : (
                e.to_status && <StatusBadge status={e.to_status} />
              )}{" "}
              <span className="text-muted">{t("detail.by", { name: e.by.full_name })}</span>
              {e.comment && <div className="text-sm"><em>{e.comment}</em></div>}
            </li>
          ))}
        </List>
      )}
    </>
  );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div>
      <dt className="text-sm text-muted">{label}</dt>
      <dd>{children}</dd>
    </div>
  );
}

type ActionProps = { detail: Detail; ctx: SessionContext; run: Run; pending: boolean };

/** Actions permises à l'utilisateur sur la demande, d'après « can » renvoyé par l'API. */
function Actions({ detail: d, ctx, run, pending }: ActionProps) {
  const t = useTranslations("Requests");
  const [reason, setReason] = useState("");
  const [carrier, setCarrier] = useState("");
  const [waybill, setWaybill] = useState("");
  const [received, setReceived] = useState<Record<number, { qty: string; reason: string }>>({});

  const any = Object.values(d.can).some(Boolean);
  if (!any) return null;

  return (
    <Card>
      <SectionTitle>{t("actions.title")}</SectionTitle>

      {(d.can.edit || d.can.submit) && (
        <ButtonGroup>
          {d.can.edit && (
            <ButtonLink href={`/requests/${d.id}/edit`} variant="secondary">
              {t("actions.edit")}
            </ButtonLink>
          )}
          {d.can.submit && (
            <Button type="button" disabled={pending} onClick={() => run(() => requestsApi.submit(ctx, d.id, d.version))}>
              {t("actions.submit")}
            </Button>
          )}
        </ButtonGroup>
      )}

      {d.can.decide && d.current_step && <DecisionPanel detail={d} ctx={ctx} run={run} pending={pending} />}

      {d.can.prepare && (
        <ButtonGroup>
          <Button type="button" disabled={pending} onClick={() => run(() => requestsApi.prepare(ctx, d.id, d.version))}>
            {t("actions.prepare")}
          </Button>
        </ButtonGroup>
      )}

      {d.can.ship && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => requestsApi.ship(ctx, d.id, d.version, { carrier: carrier.trim() || undefined, waybill_number: waybill.trim() || undefined }));
          }}
        >
          <p className="col-span-full text-muted">{t("actions.shipIntro")}</p>
          <Field>
            {t("detail.carrier")}
            <Input value={carrier} onChange={(e) => setCarrier(e.target.value)} />
          </Field>
          <Field>
            {t("detail.waybill")}
            <Input value={waybill} onChange={(e) => setWaybill(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending}>
              {t("actions.ship")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}

      {d.can.receive && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            const lines = d.items.map((i) => {
              const r = received[i.id];
              const value = r ? Number(r.qty.replace(",", ".")) : i.qty_shipped;
              return { item_id: i.id, qty_received: value, reason: r?.reason.trim() || undefined };
            });
            void run(() => requestsApi.receipt(ctx, d.id, d.version, { lines }));
          }}
        >
          <p className="col-span-full text-muted">{t("actions.receiptIntro")}</p>
          {d.items.map((i) => {
            const r = received[i.id] ?? { qty: String(i.qty_shipped), reason: "" };
            const gap = Number(r.qty.replace(",", ".")) < i.qty_shipped;
            return (
              <Fieldset key={i.id} layout="line">
                <Legend>{i.product.name}</Legend>
                <Field className="basis-40">
                  {t("detail.received")} <span className="text-sm text-muted">/ {i.qty_shipped}</span>
                  <Input
                    inputMode="decimal"
                    aria-label={`${t("detail.received")} ${i.product.code}`}
                    value={r.qty}
                    onChange={(e) => setReceived((all) => ({ ...all, [i.id]: { ...r, qty: e.target.value } }))}
                  />
                </Field>
                {gap && (
                  <Field className="grow basis-64">
                    {t("actions.gapReason")}
                    <Input required value={r.reason} onChange={(e) => setReceived((all) => ({ ...all, [i.id]: { ...r, reason: e.target.value } }))} />
                  </Field>
                )}
              </Fieldset>
            );
          })}
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending}>
              {t("actions.receipt")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}

      {(d.can.cancel || d.can.close) && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            void run(() =>
              d.can.cancel ? requestsApi.cancel(ctx, d.id, d.version, reason.trim()) : requestsApi.close(ctx, d.id, d.version, reason.trim() || undefined),
            );
          }}
        >
          <Field className="col-span-full">
            {d.can.cancel ? t("actions.cancelReason") : t("actions.closeReason")}
            <Input required={d.can.cancel} minLength={d.can.cancel ? 3 : undefined} value={reason} onChange={(e) => setReason(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" variant="secondary" disabled={pending || (d.can.cancel && reason.trim().length < 3)}>
              {d.can.cancel ? t("actions.cancel") : t("actions.close")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
    </Card>
  );
}

/**
 * Décision du valideur. À la dernière étape, l'allocation proposée (FEFO,
 * entrepôt par entrepôt) peut être ajustée avant l'approbation.
 */
function DecisionPanel({ detail: d, ctx, run, pending }: ActionProps) {
  const t = useTranslations("Requests");
  const format = useFormatter();
  const step = d.current_step!;
  const [comment, setComment] = useState("");
  const [allowPartial, setAllowPartial] = useState(d.allow_partial);
  const [availability, setAvailability] = useState<Availability[] | null>(null);
  const [allocation, setAllocation] = useState<Record<number, { warehouse_id: number | ""; quantity: string }>>({});

  useEffect(() => {
    if (!step.is_last) return;
    requestsApi
      .availability(ctx, d.id)
      .then((rows) => {
        setAvailability(rows);
        setAllocation(
          Object.fromEntries(
            rows.map((r) => [r.item_id, { warehouse_id: r.proposal?.warehouse_id ?? "", quantity: String(r.proposal?.quantity ?? 0) }]),
          ),
        );
      })
      .catch(() => setAvailability([]));
  }, [ctx, d, step.is_last]);

  const decide = (decision: "APPROUVE" | "REJETE" | "RENVOYE") =>
    run(() =>
      requestsApi.decide(ctx, d.id, d.version, {
        decision,
        comment: comment.trim() || undefined,
        allow_partial: step.is_last ? allowPartial : undefined,
        allocation:
          decision === "APPROUVE" && step.is_last
            ? Object.entries(allocation)
                .filter(([, a]) => a.warehouse_id !== "")
                .map(([item, a]) => ({ item_id: Number(item), warehouse_id: Number(a.warehouse_id), quantity: Number(a.quantity.replace(",", ".")) || 0 }))
            : undefined,
      }),
    );
  const needsReason = comment.trim().length < 3;

  return (
    <FormGrid as="div">
      <SubTitle className="col-span-full">{t("decide.title")}</SubTitle>
      <p className="col-span-full text-muted">
        {t("decide.intro", { order: step.order, count: step.count, role: step.role.name })} {step.is_last && t("decide.finalIntro")}
      </p>

      {step.is_last && availability !== null && (
        <Table className="col-span-full">
          <thead>
            <Tr>
              <Th>{t("detail.product")}</Th>
              <Th align="right">{t("detail.requested")}</Th>
              <Th>{t("decide.warehouse")}</Th>
              <Th align="right">{t("decide.toServe")}</Th>
            </Tr>
          </thead>
          <tbody>
            {availability.map((row) => {
              const a = allocation[row.item_id] ?? { warehouse_id: "", quantity: "0" };
              const set = (patch: Partial<typeof a>) => setAllocation((all) => ({ ...all, [row.item_id]: { ...a, ...patch } }));
              return (
                <Tr key={row.item_id}>
                  <Td>
                    {row.product.name}
                    <div className="text-xs text-muted">{row.product.code}</div>
                  </Td>
                  <Td align="right">{format.number(row.qty_requested, "quantity")}</Td>
                  <Td>
                    <Select className="min-w-40"
                      aria-label={`${t("decide.warehouse")} ${row.product.code}`}
                      value={a.warehouse_id}
                      onChange={(e) => {
                        const wid = e.target.value === "" ? "" : Number(e.target.value);
                        const stock = row.warehouses.find((w) => w.id === wid)?.qty_available ?? 0;
                        set({ warehouse_id: wid, quantity: String(Math.min(stock, row.qty_requested)) });
                      }}
                    >
                      <option value="">{row.warehouses.every((w) => w.qty_available <= 0) ? t("decide.noStock") : "—"}</option>
                      {row.warehouses.map((w) => (
                        <option key={w.id} value={w.id}>
                          {w.code} · {t("decide.available", { qty: format.number(w.qty_available, "quantity") })}
                        </option>
                      ))}
                    </Select>
                  </Td>
                  <Td align="right">
                    <Input className="ml-auto w-24 text-right"
                      inputMode="decimal"
                      aria-label={`${t("decide.toServe")} ${row.product.code}`}
                      value={a.quantity}
                      onChange={(e) => set({ quantity: e.target.value })}
                      disabled={a.warehouse_id === ""}
                    />
                  </Td>
                </Tr>
              );
            })}
          </tbody>
        </Table>
      )}
      {step.is_last && (
        <CheckField className="col-span-full">
          <Checkbox checked={allowPartial} onChange={(e) => setAllowPartial(e.target.checked)} />
          {t("decide.allowPartial")}
        </CheckField>
      )}
      <Field className="col-span-full">
        {t("decide.commentRequired")}
        <Input value={comment} onChange={(e) => setComment(e.target.value)} />
      </Field>
      <ButtonGroup className="col-span-full">
        <Button type="button" disabled={pending} onClick={() => decide("APPROUVE")}>
          {t("decide.approve")}
        </Button>
        <Button type="button" variant="secondary" disabled={pending || needsReason} onClick={() => decide("RENVOYE")}>
          {t("decide.return")}
        </Button>
        <Button type="button" variant="secondary" disabled={pending || needsReason} onClick={() => decide("REJETE")}>
          {t("decide.reject")}
        </Button>
      </ButtonGroup>
    </FormGrid>
  );
}
