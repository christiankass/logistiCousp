"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type ReactNode } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { parseNumber, procurementApi, type PurchaseOptions, type PurchaseRequestDetail as Detail } from "@/lib/procurement";
import {
  Alert,
  Badge,
  Button,
  ButtonGroup,
  ButtonLink,
  Card,
  Facts,
  Field,
  FormGrid,
  Input,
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
import { ProcurementNav } from "./ProcurementNav";
import { PurchaseOrderBadge, PurchaseRequestBadge } from "./StatusBadges";

type Run = (action: () => Promise<Detail>) => Promise<boolean>;

/** Fiche d'une demande d'achat : lignes, validation, offres des fournisseurs et bon de commande. */
export function PurchaseRequestDetail({ id }: { id: number }) {
  const t = useTranslations("Procurement");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [options, setOptions] = useState<PurchaseOptions | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    procurementApi.request(ctx, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    procurementApi.options(ctx).then(setOptions).catch(() => setOptions(null));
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
      setNotice(t("detail.saved", { number: updated.number, status: t(`requestStatus.${updated.status}`) }));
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
  const money = (n: number | null, currency = d.currency) => (n === null ? "—" : format.number(n, { style: "currency", currency }));

  return (
    <>
      <ProcurementNav user={session.user} current={null} />
      <p>
        <TextLink href="/procurement">← {t("detail.back")}</TextLink>
      </p>
      <PageTitle>
        {d.number} <PurchaseRequestBadge status={d.status} />
      </PageTitle>
      {d.current_step && (
        <p className="text-muted">{t("detail.step", { order: d.current_step.order, count: d.current_step.count, role: d.current_step.role.name })}</p>
      )}

      <Card as="div">
        <Facts>
          <Fact label={t("detail.organization")}>{d.organization.code}</Fact>
          <Fact label={t("detail.department")}>{d.department?.name ?? "—"}</Fact>
          <Fact label={t("detail.createdBy")}>{d.created_by.full_name}</Fact>
          <Fact label={t("detail.estimated")}>{money(d.estimated_amount)}</Fact>
          {d.budget_line && <Fact label={t("detail.budgetLine")}>{d.budget_line}</Fact>}
          {d.origin_request && (
            <Fact label={t("detail.origin")}>
              <TextLink href={`/requests/${d.origin_request.id}`}>{d.origin_request.number}</TextLink>
            </Fact>
          )}
          {d.justification && <Fact label={t("detail.justification")}>{d.justification}</Fact>}
          {d.cancel_reason && <Fact label={t("detail.cancelReason")}>{d.cancel_reason}</Fact>}
        </Facts>
        {d.requires_competition && <p className="text-sm text-muted">{t("detail.competition", { min: d.min_quotations })}</p>}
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
            <Th align="right">{t("detail.quantity")}</Th>
            <Th align="right">{t("detail.unitPrice")}</Th>
            <Th align="right">{t("detail.lineTotal")}</Th>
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
              <Td align="right">{format.number(i.quantity, "quantity")}</Td>
              <Td align="right">{money(i.estimated_unit_price)}</Td>
              <Td align="right">{i.estimated_unit_price === null ? "—" : money(i.quantity * i.estimated_unit_price)}</Td>
            </Tr>
          ))}
        </tbody>
      </Table>

      <Quotations detail={d} ctx={session} run={run} pending={pending} options={options} />

      {d.can.order && options && <OrderForm detail={d} ctx={session} options={options} />}

      {d.purchase_orders.length > 0 && (
        <>
          <SectionTitle>{t("detail.orders")}</SectionTitle>
          <List>
            {d.purchase_orders.map((o) => (
              <li key={o.id}>
                <TextLink href={`/procurement/orders/${o.id}`}>
                  <strong>{o.number}</strong>
                </TextLink>{" "}
                <PurchaseOrderBadge status={o.status} /> · {o.supplier_name} · {money(o.total_amount, o.currency)}
              </li>
            ))}
          </List>
        </>
      )}

      <SectionTitle>{t("detail.decisions")}</SectionTitle>
      {d.decisions.length === 0 ? (
        <p className="text-muted">{t("detail.noDecision")}</p>
      ) : (
        <List ordered>
          {d.decisions.map((e, n) => (
            <li key={n}>
              <span className="text-sm text-muted">{format.dateTime(new Date(e.at), "withTime")}</span>{" "}
              <strong>
                {t(`decision.${e.decision}`)} – {t("detail.stepN", { order: e.step.order, role: e.step.role.name })}
              </strong>{" "}
              <span className="text-muted">{t("detail.by", { name: e.by.full_name })}</span>
              {e.comment && (
                <div className="text-sm">
                  <em>{e.comment}</em>
                </div>
              )}
            </li>
          ))}
        </List>
      )}
    </>
  );
}

export function Fact({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div>
      <dt className="text-sm text-muted">{label}</dt>
      <dd>{children}</dd>
    </div>
  );
}

type ActionProps = { detail: Detail; ctx: SessionContext; run: Run; pending: boolean };

function Actions({ detail: d, ctx, run, pending }: ActionProps) {
  const t = useTranslations("Procurement");
  const [comment, setComment] = useState("");
  const [reason, setReason] = useState("");
  if (!d.can.edit && !d.can.submit && !d.can.decide && !d.can.cancel) return null;
  const needsReason = comment.trim().length < 3;

  return (
    <Card>
      <SectionTitle>{t("actions.title")}</SectionTitle>
      {(d.can.edit || d.can.submit) && (
        <ButtonGroup>
          {d.can.edit && (
            <ButtonLink href={`/procurement/${d.id}/edit`} variant="secondary">
              {t("actions.edit")}
            </ButtonLink>
          )}
          {d.can.submit && (
            <Button type="button" disabled={pending} onClick={() => run(() => procurementApi.submit(ctx, d.id))}>
              {t("actions.submit")}
            </Button>
          )}
        </ButtonGroup>
      )}

      {d.can.decide && d.current_step && (
        <FormGrid as="div">
          <p className="col-span-full text-muted">{t("decide.intro", { order: d.current_step.order, count: d.current_step.count, role: d.current_step.role.name })}</p>
          <Field className="col-span-full">
            {t("decide.comment")}
            <Input value={comment} onChange={(e) => setComment(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="button" disabled={pending} onClick={() => run(() => procurementApi.decide(ctx, d.id, "APPROUVE", comment.trim() || undefined))}>
              {t("decide.approve")}
            </Button>
            <Button type="button" variant="secondary" disabled={pending || needsReason} onClick={() => run(() => procurementApi.decide(ctx, d.id, "RENVOYE", comment.trim()))}>
              {t("decide.return")}
            </Button>
            <Button type="button" variant="secondary" disabled={pending || needsReason} onClick={() => run(() => procurementApi.decide(ctx, d.id, "REJETE", comment.trim()))}>
              {t("decide.reject")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}

      {d.can.cancel && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => procurementApi.cancelRequest(ctx, d.id, reason.trim()));
          }}
        >
          <Field className="col-span-full">
            {t("actions.cancelReason")}
            <Input required minLength={3} value={reason} onChange={(e) => setReason(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" variant="secondary" disabled={pending || reason.trim().length < 3}>
              {t("actions.cancel")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
    </Card>
  );
}

/** Offres reçues (RG-30) : saisie, retrait, choix motivé d'une seule offre. */
function Quotations({ detail: d, ctx, run, pending, options }: ActionProps & { options: PurchaseOptions | null }) {
  const t = useTranslations("Procurement");
  const format = useFormatter();
  const [supplierId, setSupplierId] = useState<number | "">("");
  const [amount, setAmount] = useState("");
  const [days, setDays] = useState("");
  const [validUntil, setValidUntil] = useState("");
  const [choice, setChoice] = useState<{ id: number; reason: string } | null>(null);

  if (!d.can.quote && d.quotations.length === 0) return null;
  const quoted = new Set(d.quotations.map((q) => q.supplier.id));
  const suppliers = (options?.suppliers ?? []).filter((s) => !quoted.has(s.id));

  return (
    <>
      <SectionTitle>{t("quotes.title")}</SectionTitle>
      {d.quotations.length === 0 ? (
        <p className="text-muted">{t("quotes.none")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("quotes.supplier")}</Th>
              <Th align="right">{t("quotes.amount")}</Th>
              <Th align="right">{t("quotes.days")}</Th>
              <Th>{t("quotes.validUntil")}</Th>
              <Th>{t("quotes.choice")}</Th>
            </Tr>
          </thead>
          <tbody>
            {d.quotations.map((q) => (
              <Tr key={q.id}>
                <Td>{q.supplier.name}</Td>
                <Td align="right">{format.number(q.total_amount, { style: "currency", currency: q.currency })}</Td>
                <Td align="right">{q.delivery_days ?? "—"}</Td>
                <Td>{q.valid_until ? format.dateTime(new Date(`${q.valid_until}T00:00:00`), "short") : "—"}</Td>
                <Td>
                  {q.is_selected ? (
                    <>
                      <Badge tone="ok">{t("quotes.selected")}</Badge>
                      {q.selection_reason && <div className="text-xs text-muted">{q.selection_reason}</div>}
                    </>
                  ) : (
                    d.can.quote && (
                      <ButtonGroup>
                        <Button type="button" variant="secondary" size="sm" disabled={pending} onClick={() => setChoice({ id: q.id, reason: "" })}>
                          {t("quotes.select")}
                        </Button>
                        <Button type="button" variant="secondary" size="sm" disabled={pending} onClick={() => run(() => procurementApi.deleteQuotation(ctx, d.id, q.id))}>
                          {t("quotes.remove")}
                        </Button>
                      </ButtonGroup>
                    )
                  )}
                </Td>
              </Tr>
            ))}
          </tbody>
        </Table>
      )}

      {choice && (
        <FormGrid
          card
          onSubmit={async (e) => {
            e.preventDefault();
            if (await run(() => procurementApi.selectQuotation(ctx, d.id, choice.id, choice.reason.trim()))) setChoice(null);
          }}
        >
          <Field className="col-span-full">
            {t("quotes.reason")}
            <Input required minLength={3} value={choice.reason} onChange={(e) => setChoice({ ...choice, reason: e.target.value })} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending || choice.reason.trim().length < 3}>
              {t("quotes.confirmSelect")}
            </Button>
            <Button type="button" variant="secondary" onClick={() => setChoice(null)}>
              {t("quotes.cancel")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}

      {d.can.quote && (
        <FormGrid
          card
          onSubmit={async (e) => {
            e.preventDefault();
            if (supplierId === "") return;
            const ok = await run(() =>
              procurementApi.addQuotation(ctx, d.id, {
                supplier_id: supplierId,
                total_amount: parseNumber(amount),
                delivery_days: days.trim() === "" ? undefined : Number(days),
                valid_until: validUntil || undefined,
              }),
            );
            if (ok) {
              setSupplierId("");
              setAmount("");
              setDays("");
              setValidUntil("");
            }
          }}
        >
          <SubTitle className="col-span-full">{t("quotes.add")}</SubTitle>
          <Field>
            {t("quotes.supplier")}
            <Select required value={supplierId} onChange={(e) => setSupplierId(e.target.value === "" ? "" : Number(e.target.value))}>
              <option value="">—</option>
              {suppliers.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name} ({s.code})
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("quotes.amount")} ({d.currency})
            <Input required inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} />
          </Field>
          <Field>
            {t("quotes.days")}
            <Input inputMode="numeric" value={days} onChange={(e) => setDays(e.target.value)} />
          </Field>
          <Field>
            {t("quotes.validUntil")}
            <Input type="date" value={validUntil} onChange={(e) => setValidUntil(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending || supplierId === "" || !(parseNumber(amount) >= 0) || amount.trim() === ""}>
              {t("quotes.save")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
    </>
  );
}

/** Bon de commande issu de la demande : entrepôt de livraison, prix unitaires, fournisseur si aucune offre n'est retenue. */
function OrderForm({ detail: d, ctx, options }: { detail: Detail; ctx: SessionContext; options: PurchaseOptions }) {
  const t = useTranslations("Procurement");
  const router = useRouter();
  const selected = d.quotations.find((q) => q.is_selected);
  const warehouses = options.warehouses.filter((w) => w.organization_id === d.organization.id);
  const [warehouseId, setWarehouseId] = useState<number | "">(warehouses.length === 1 ? warehouses[0].id : "");
  const [supplierId, setSupplierId] = useState<number | "">("");
  const [expected, setExpected] = useState("");
  const [prices, setPrices] = useState<Record<number, string>>(
    Object.fromEntries(d.items.map((i) => [i.id, i.estimated_unit_price === null ? "" : String(i.estimated_unit_price)])),
  );
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);
  const blocked = !selected && (d.requires_competition || d.quotations.length > 0);

  return (
    <FormGrid
      card
      onSubmit={async (e) => {
        e.preventDefault();
        if (warehouseId === "") return;
        setPending(true);
        setError(null);
        try {
          const po = await procurementApi.createOrder(ctx, {
            purchase_request_id: d.id,
            supplier_id: selected ? undefined : supplierId === "" ? undefined : supplierId,
            delivery_warehouse_id: warehouseId,
            expected_date: expected || undefined,
            lines: d.items.map((i) => ({ purchase_request_item_id: i.id, unit_price: parseNumber(prices[i.id] ?? "") })),
          });
          router.push(`/procurement/orders/${po.id}`);
        } catch (err) {
          setError(err instanceof ApiError ? err.userMessage : t("networkError"));
          setPending(false);
        }
      }}
    >
      <SectionTitle className="col-span-full">{t("order.title")}</SectionTitle>
      {blocked ? (
        <p className="col-span-full text-muted">{t("order.selectFirst", { min: d.min_quotations || 1 })}</p>
      ) : (
        <>
          <p className="col-span-full text-muted">{selected ? t("order.withQuote", { supplier: selected.supplier.name }) : t("order.direct")}</p>
          {!selected && (
            <Field>
              {t("quotes.supplier")}
              <Select required value={supplierId} onChange={(e) => setSupplierId(e.target.value === "" ? "" : Number(e.target.value))}>
                <option value="">—</option>
                {options.suppliers.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.name} ({s.code})
                  </option>
                ))}
              </Select>
            </Field>
          )}
          <Field>
            {t("order.warehouse")}
            <Select required value={warehouseId} onChange={(e) => setWarehouseId(e.target.value === "" ? "" : Number(e.target.value))}>
              <option value="">—</option>
              {warehouses.map((w) => (
                <option key={w.id} value={w.id}>
                  {w.code} – {w.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("order.expected")}
            <Input type="date" value={expected} onChange={(e) => setExpected(e.target.value)} />
          </Field>
          {d.items.map((i) => (
            <Field key={i.id}>
              {t("order.priceFor", { product: i.product.code })}
              <Input required inputMode="decimal" value={prices[i.id] ?? ""} onChange={(e) => setPrices((p) => ({ ...p, [i.id]: e.target.value }))} />
            </Field>
          ))}
          {error && <Alert role="alert" tone="danger" className="col-span-full">{error}</Alert>}
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending || warehouseId === "" || (!selected && supplierId === "")}>
              {t("order.create")}
            </Button>
          </ButtonGroup>
        </>
      )}
    </FormGrid>
  );
}
