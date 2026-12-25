"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { maintenanceApi, type TicketDetail as Detail } from "@/lib/maintenance";
import { parseNumber } from "@/lib/procurement";
import { stockApi, type Balance } from "@/lib/stock";
import {
  Alert,
  Alerts,
  Button,
  ButtonGroup,
  Card,
  CardGrid,
  Checkbox,
  CheckField,
  Fact,
  Facts,
  Field,
  Fieldset,
  FormGrid,
  Input,
  Legend,
  PageTitle,
  SectionTitle,
  Select,
  SubTitle,
  Table,
  Td,
  Textarea,
  TextLink,
  Th,
  Tr,
} from "../ui";
import { useSession, type SessionContext } from "../useSession";
import { MaintenanceNav, PriorityBadge, TicketBadge } from "./MaintenanceNav";

type Run = (action: () => Promise<Detail>) => Promise<boolean>;

/** Fiche ticket : affectation, travaux, pièces, résolution et validation (RG-45, RG-02). */
export function TicketDetail({ id }: { id: number }) {
  const t = useTranslations("Maintenance");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    maintenanceApi.ticket(ctx, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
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
      setNotice(t("detail.saved", { number: updated.number, status: t(`status.${updated.status}`) }));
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
        <MaintenanceNav user={session.user} current={null} />
        {error ? <Alerts error={error} /> : <p className="text-muted">{t("loading")}</p>}
      </>
    );
  }
  const d = detail;
  const when = (v: string | null) => (v ? format.dateTime(new Date(v), "withTime") : "—");
  const money = (v: number) => format.number(v, { style: "currency", currency: d.currency });
  const targetHref = d.target.kind === "ASSET" ? `/assets/${d.target.id}` : `/fleet/vehicles/${d.target.id}`;

  return (
    <>
      <MaintenanceNav user={session.user} current={null} />
      <p>
        <TextLink href="/maintenance">← {t("detail.back")}</TextLink>
      </p>
      <PageTitle>
        {d.number} <TicketBadge status={d.status} /> <PriorityBadge priority={d.priority} />
      </PageTitle>
      <CardGrid>
        <Card>
          <SectionTitle>{t("detail.problem")}</SectionTitle>
          <p>{d.description}</p>
          <Facts>
            <Fact label={t(`kind.${d.target.kind}`)}>
              <TextLink href={targetHref}>{d.target.code}</TextLink> · {d.target.label}
            </Fact>
            <Fact label={t("detail.targetStatus")}>{d.target.status ? t(`targetStatus.${d.target.status}`) : "—"}</Fact>
            <Fact label={t("detail.site")}>{d.site.code} – {d.site.name}</Fact>
            <Fact label={t("detail.type")}>{t(`type.${d.ticket_type}`)}{d.plan && ` · ${d.plan.name}`}</Fact>
            <Fact label={t("detail.reportedBy")}>{d.reported_by.full_name} · {when(d.created_at)}</Fact>
            {d.previous_status && <Fact label={t("detail.previousStatus")}>{t(`targetStatus.${d.previous_status}`)}</Fact>}
          </Facts>
        </Card>
        <Card>
          <SectionTitle>{t("detail.work")}</SectionTitle>
          <Facts>
            <Fact label={t("detail.technician")}>{d.technician?.full_name ?? d.external_provider ?? "—"}</Fact>
            {d.scheduled_for && <Fact label={t("detail.scheduled")}>{when(d.scheduled_for)}</Fact>}
            {d.resolution_notes && <Fact label={t("detail.resolution")}>{d.resolution_notes}</Fact>}
            {d.resolved_by && <Fact label={t("detail.resolvedBy")}>{d.resolved_by.full_name} · {when(d.resolved_at)}</Fact>}
            {d.validated_by && <Fact label={t("detail.validatedBy")}>{d.validated_by.full_name}</Fact>}
            {d.status_reason && <Fact label={t("detail.reason")}>{d.status_reason}</Fact>}
            <Fact label={t("detail.cost")}>
              {t("detail.costBreakdown", { parts: money(d.parts_cost), labor: money(d.labor_cost), total: money(d.total_cost) })}
            </Fact>
          </Facts>
        </Card>
      </CardGrid>
      <Alerts notice={notice} error={error} />
      {d.validation_blocked && <Alert tone="danger">{t("detail.validationBlocked")}</Alert>}
      <Actions detail={d} ctx={session} run={run} pending={pending} />
      <SectionTitle>{t("parts.title")}</SectionTitle>
      {d.parts.length === 0 ? (
        <p className="text-muted">{t("parts.none")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("parts.description")}</Th>
              <Th>{t("parts.source")}</Th>
              <Th align="right">{t("parts.quantity")}</Th>
              <Th align="right">{t("parts.unitCost")}</Th>
              <Th align="right">{t("parts.total")}</Th>
            </Tr>
          </thead>
          <tbody>
            {d.parts.map((p) => (
              <Tr key={p.id}>
                <Td>{p.description}</Td>
                <Td>
                  {t(`parts.${p.source}`)}
                  {p.warehouse_code && <div className="text-xs text-muted">{[p.warehouse_code, p.lot_number].filter(Boolean).join(" · ")}</div>}
                </Td>
                <Td align="right">{format.number(p.quantity, "quantity")}</Td>
                <Td align="right">{p.unit_cost === null ? "—" : money(p.unit_cost)}</Td>
                <Td align="right">{p.total === null ? "—" : money(p.total)}</Td>
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
      {d.can.add_part && <PartForm detail={d} ctx={session} run={run} pending={pending} />}
    </>
  );
}

function Actions({ detail: d, ctx, run, pending }: { detail: Detail; ctx: SessionContext; run: Run; pending: boolean }) {
  const t = useTranslations("Maintenance");
  const [technician, setTechnician] = useState(d.technician ? String(d.technician.id) : "");
  const [provider, setProvider] = useState(d.external_provider ?? "");
  const [scheduled, setScheduled] = useState("");
  const [notes, setNotes] = useState("");
  const [labor, setLabor] = useState("");
  const [comment, setComment] = useState("");
  const [reason, setReason] = useState("");
  const c = d.can;
  if (!c.assign && !c.cancel && !c.start && !c.hold && !c.resume && !c.resolve && !c.validate) return null;

  return (
    <Card>
      <SectionTitle>{t("actions.title")}</SectionTitle>
      {c.assign && d.technicians && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => maintenanceApi.assign(ctx, d.id, {
              technician_id: technician ? Number(technician) : null,
              external_provider: provider.trim() || null,
              scheduled_for: scheduled ? new Date(scheduled).toISOString() : null,
            }));
          }}
        >
          <SubTitle className="col-span-full">{d.status === "AFFECTE" ? t("actions.reassign") : t("actions.assign")}</SubTitle>
          <Field>
            {t("actions.technician")}
            <Select value={technician} onChange={(e) => setTechnician(e.target.value)}>
              <option value="">{t("actions.noTechnician")}</option>
              {d.technicians.map((u) => (
                <option key={u.id} value={u.id}>
                  {u.full_name} ({t("actions.load", { count: u.open_tickets })})
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("actions.provider")}
            <Input value={provider} onChange={(e) => setProvider(e.target.value)} maxLength={200} placeholder={t("actions.providerPlaceholder")} />
          </Field>
          <Field>
            {t("actions.scheduled")}
            <Input type="datetime-local" value={scheduled} onChange={(e) => setScheduled(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending || (!technician && !provider.trim())}>{t("actions.assignSubmit")}</Button>
          </ButtonGroup>
        </FormGrid>
      )}
      {(c.start || c.hold || c.resume) && <ButtonGroup>
        {c.start && (
          <Button type="button" disabled={pending} onClick={() => void run(() => maintenanceApi.step(ctx, d.id, "start"))}>
            {t("actions.start")}
          </Button>
        )}
        {c.hold && (
          <Button type="button" variant="secondary" disabled={pending} onClick={() => void run(() => maintenanceApi.step(ctx, d.id, "hold"))}>
            {t("actions.hold")}
          </Button>
        )}
        {c.resume && (
          <Button type="button" disabled={pending} onClick={() => void run(() => maintenanceApi.step(ctx, d.id, "resume"))}>
            {t("actions.resume")}
          </Button>
        )}
      </ButtonGroup>}
      {c.resolve && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => maintenanceApi.resolve(ctx, d.id, { resolution_notes: notes.trim(), labor_cost: labor.trim() ? parseNumber(labor) : null }));
          }}
        >
          <SubTitle className="col-span-full">{t("actions.resolve")}</SubTitle>
          <Field className="col-span-full">
            {t("actions.notes")}
            <Textarea required minLength={3} rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} placeholder={t("actions.notesPlaceholder")} />
          </Field>
          <Field>
            {t("actions.labor", { currency: d.currency })}
            <Input inputMode="decimal" value={labor} onChange={(e) => setLabor(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending}>{t("actions.resolveSubmit")}</Button>
          </ButtonGroup>
        </FormGrid>
      )}
      {c.validate && (
        <FormGrid onSubmit={(e) => e.preventDefault()}>
          <SubTitle className="col-span-full">{t("actions.validate")}</SubTitle>
          <p className="col-span-full text-sm text-muted">{t("actions.validateIntro")}</p>
          <Field className="col-span-full">
            {t("actions.comment")}
            <Input value={comment} onChange={(e) => setComment(e.target.value)} maxLength={1000} placeholder={t("actions.commentPlaceholder")} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="button" disabled={pending} onClick={() => void run(() => maintenanceApi.validate(ctx, d.id, "APPROUVE", comment.trim() || undefined))}>
              {t("actions.approve")}
            </Button>
            <Button type="button" variant="danger" disabled={pending || comment.trim().length < 3} onClick={() => void run(() => maintenanceApi.validate(ctx, d.id, "REJETE", comment.trim()))}>
              {t("actions.reject")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
      {c.cancel && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => maintenanceApi.cancel(ctx, d.id, reason.trim()));
          }}
        >
          <SubTitle className="col-span-full">{t("actions.cancel")}</SubTitle>
          <Field className="col-span-full">
            {t("actions.reason")}
            <Input required minLength={3} value={reason} onChange={(e) => setReason(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" variant="danger" disabled={pending}>{t("actions.cancelSubmit")}</Button>
          </ButtonGroup>
        </FormGrid>
      )}
    </Card>
  );
}

/** Pièce utilisée : sortie du stock (FEFO) ou achat externe. */
function PartForm({ detail: d, ctx, run, pending }: { detail: Detail; ctx: SessionContext; run: Run; pending: boolean }) {
  const t = useTranslations("Maintenance.parts");
  const format = useFormatter();
  const fromStock = (d.warehouses?.length ?? 0) > 0;
  const [source, setSource] = useState<"STOCK" | "EXTERNE">(fromStock ? "STOCK" : "EXTERNE");
  const [warehouse, setWarehouse] = useState(d.warehouses?.[0] ? String(d.warehouses[0].id) : "");
  const [balances, setBalances] = useState<Balance[]>([]);
  const [product, setProduct] = useState("");
  const [description, setDescription] = useState("");
  const [quantity, setQuantity] = useState("1");
  const [cost, setCost] = useState("");

  useEffect(() => {
    if (source !== "STOCK" || !warehouse) return;
    stockApi.balances(ctx, { warehouse_id: Number(warehouse), by: "product", only_in_stock: true }).then(setBalances).catch(() => setBalances([]));
  }, [ctx, source, warehouse]);

  return (
    <FormGrid
      card
      onSubmit={(e) => {
        e.preventDefault();
        const qty = parseNumber(quantity);
        void run(() => maintenanceApi.addPart(ctx, d.id, source === "STOCK"
          ? { warehouse_id: Number(warehouse), product_id: Number(product), quantity: qty }
          : { description: description.trim(), quantity: qty, unit_cost: cost.trim() ? parseNumber(cost) : null },
        )).then((ok) => {
          if (ok) {
            setProduct("");
            setDescription("");
            setQuantity("1");
            setCost("");
          }
        });
      }}
    >
      <SubTitle className="col-span-full">{t("add")}</SubTitle>
      {fromStock && (
        <Fieldset layout="checks">
          <Legend>{t("source")}</Legend>
          {(["STOCK", "EXTERNE"] as const).map((s) => (
            <CheckField key={s}>
              <Checkbox type="radio" name="source" checked={source === s} onChange={() => setSource(s)} /> {t(s)}
            </CheckField>
          ))}
        </Fieldset>
      )}
      {source === "STOCK" ? (
        <>
          <Field>
            {t("warehouse")}
            <Select value={warehouse} onChange={(e) => setWarehouse(e.target.value)}>
              {d.warehouses?.map((w) => (
                <option key={w.id} value={w.id}>
                  {w.code} – {w.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("product")}
            <Select required value={product} onChange={(e) => setProduct(e.target.value)}>
              <option value="">{t("choose")}</option>
              {balances.map((b) => (
                <option key={b.product.id} value={b.product.id}>
                  {b.product.code} · {b.product.name} ({t("available", { qty: format.number(b.qty_available, "quantity"), unit: b.product.unit_code })})
                </option>
              ))}
            </Select>
          </Field>
        </>
      ) : (
        <>
          <Field>
            {t("description")}
            <Input required minLength={2} maxLength={200} value={description} onChange={(e) => setDescription(e.target.value)} />
          </Field>
          <Field>
            {t("unitCost")} ({d.currency})
            <Input inputMode="decimal" value={cost} onChange={(e) => setCost(e.target.value)} />
          </Field>
        </>
      )}
      <Field>
        {t("quantity")}
        <Input required inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} />
      </Field>
      <p className="col-span-full text-sm text-muted">{source === "STOCK" ? t("stockHint") : t("externalHint")}</p>
      <ButtonGroup className="col-span-full">
        <Button type="submit" disabled={pending}>{t("submit")}</Button>
      </ButtonGroup>
    </FormGrid>
  );
}
