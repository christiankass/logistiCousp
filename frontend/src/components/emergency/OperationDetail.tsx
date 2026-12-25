"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { emergencyApi, type EmergencyOptions, type Need, type OperationDetail as Detail, type OperationStatus, type TeamRole } from "@/lib/emergency";
import { parseNumber } from "@/lib/procurement";
import { toDate } from "@/lib/date";
import {
  Alerts,
  Badge,
  Button,
  ButtonGroup,
  ButtonLink,
  Card,
  CardGrid,
  Fact,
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
  Textarea,
  TextLink,
  Th,
  Tr,
} from "../ui";
import { useSession, type SessionContext } from "../useSession";
import { EmergencyNav, OperationBadge, ShipmentBadge } from "./EmergencyNav";

type Act = (action: () => Promise<string>) => Promise<boolean>;

/** Fiche d'une opération : besoins et couverture, préemption (RG-50), mobilisation, équipes, ressources (RG-51). */
export function OperationDetail({ id }: { id: number }) {
  const t = useTranslations("Emergency");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [options, setOptions] = useState<EmergencyOptions | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    const fail = (e: unknown) => setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    emergencyApi.get(ctx, id).then(setDetail).catch(fail);
    emergencyApi.options(ctx).then(setOptions).catch(fail);
  }, [ctx, id, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;

  const act: Act = async (action) => {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      const message = await action();
      setDetail(await emergencyApi.get(session, id));
      setNotice(message);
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
        <EmergencyNav user={session.user} current={null} />
        {error ? <Alerts error={error} /> : <p className="text-muted">{t("loading")}</p>}
      </>
    );
  }
  const d = detail;
  const date = (v: string) => format.dateTime(toDate(v), "short");
  const qty = (v: number) => format.number(v, "quantity");

  return (
    <>
      <EmergencyNav user={session.user} current={null} />
      <p>
        <TextLink href="/emergencies">← {t("detail.back")}</TextLink>
      </p>
      <PageTitle>
        {d.code} <OperationBadge status={d.status} />
      </PageTitle>
      <p className="text-muted">{d.name}</p>
      <Card as="div">
        <Facts>
          <Fact label={t("detail.hazard")}>{t(`hazard.${d.hazard}`)}</Fact>
          <Fact label={t("detail.province")}>{d.province.name}</Fact>
          <Fact label={t("detail.coordinator")}>{d.coordinator.full_name}</Fact>
          <Fact label={t("detail.started")}>{format.dateTime(new Date(d.started_at), "short")}</Fact>
          {d.ended_at && <Fact label={t("detail.ended")}>{format.dateTime(new Date(d.ended_at), "short")}</Fact>}
          {d.zone_description && <Fact label={t("detail.zone")}>{d.zone_description}</Fact>}
          {d.closing_notes && <Fact label={t("detail.closingNotes")}>{d.closing_notes}</Fact>}
        </Facts>
        <ButtonGroup>
          <ButtonLink href={`/emergencies/${d.id}/report`} variant="secondary">
            {t("detail.report")}
          </ButtonLink>
        </ButtonGroup>
      </Card>
      <Alerts notice={notice} error={error} />
      {d.next_statuses.length > 0 && <PhaseCard detail={d} ctx={session} act={act} pending={pending} />}

      <SectionTitle>{t("needs.title")}</SectionTitle>
      <p className="text-sm text-muted">{t("needs.intro")}</p>
      {d.needs.length === 0 ? (
        <p className="text-muted">{t("needs.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("needs.product")}</Th>
              <Th align="right">{t("needs.needed")}</Th>
              <Th align="right">{t("needs.approved")}</Th>
              <Th align="right">{t("needs.shipped")}</Th>
              <Th align="right">{t("needs.held")}</Th>
              <Th>{t("needs.coverage")}</Th>
              <Th>{t("needs.stock")}</Th>
              {d.can.contribute && <Th />}
            </Tr>
          </thead>
          <tbody>
            {d.needs.map((n) => (
              <Tr key={n.id}>
                <Td>
                  {n.product.code}
                  <div className="text-xs text-muted">{n.product.name}</div>
                </Td>
                <Td align="right">{qty(n.qty_needed)} {n.product.unit_code}</Td>
                <Td align="right">{qty(n.qty_approved)}</Td>
                <Td align="right">{qty(n.qty_shipped)}</Td>
                <Td align="right">{n.qty_held > 0 ? qty(n.qty_held) : "—"}</Td>
                <Td>
                  <Coverage value={n.coverage} />
                </Td>
                <Td className="text-xs">
                  {n.stock.length === 0
                    ? "—"
                    : n.stock.map((s) => (
                        <div key={s.warehouse_id}>
                          {t("needs.stockLine", { warehouse: s.warehouse_code, available: qty(s.available) })}
                          {s.preemptable > 0 && <span className="text-muted"> · {t("needs.preemptable", { qty: qty(s.preemptable) })}</span>}
                        </div>
                      ))}
                </Td>
                {d.can.contribute && (
                  <Td>
                    <Button type="button" variant="secondary" size="sm" disabled={pending}
                      onClick={() => void act(async () => {
                        await emergencyApi.deleteNeed(session, d.id, n.id);
                        return t("needs.deleted", { product: n.product.code });
                      })}
                    >
                      {t("needs.delete")}
                    </Button>
                  </Td>
                )}
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
      {d.can.contribute && options && <NeedForm detail={d} options={options} ctx={session} act={act} pending={pending} />}
      {d.can.preempt && d.needs.length > 0 && <PreemptForm detail={d} ctx={session} act={act} pending={pending} />}
      {d.holds.length > 0 && (
        <>
          <SubTitle>{t("holds.title")}</SubTitle>
          <List>
            {d.holds.map((h) => (
              <li key={`${h.warehouse_code}-${h.product_code}`}>
                {t("holds.line", { qty: qty(h.quantity), unit: h.unit_code, product: h.product_name, warehouse: h.warehouse_code })}
                <span className="text-sm text-muted"> · {t("holds.until", { date: format.dateTime(new Date(h.expires_at), "withTime") })}</span>
              </li>
            ))}
          </List>
        </>
      )}

      {d.can.mobilize && options && <MobilizeForm detail={d} options={options} ctx={session} act={act} pending={pending} />}

      <CardGrid>
        <Card>
          <SectionTitle>{t("resources.requests")}</SectionTitle>
          {d.requests.length === 0 ? (
            <p className="text-muted">{t("resources.none")}</p>
          ) : (
            <List>
              {d.requests.map((r) => (
                <li key={r.id}>
                  <TextLink href={`/requests/${r.id}`}>{r.number}</TextLink> <Badge>{t(`requestStatus.${r.status}`)}</Badge>
                  <div className="text-sm text-muted">{r.requester} → {r.destination}</div>
                </li>
              ))}
            </List>
          )}
        </Card>
        <Card>
          <SectionTitle>{t("resources.missions")}</SectionTitle>
          {d.missions.length === 0 ? (
            <p className="text-muted">{t("resources.none")}</p>
          ) : (
            <List>
              {d.missions.map((m) => (
                <li key={m.id}>
                  <TextLink href={`/fleet/missions/${m.id}`}>{m.number}</TextLink> · {m.destination}
                  <div className="text-sm text-muted">{[m.plate_number, m.distance_km !== null && `${format.number(m.distance_km)} km`].filter(Boolean).join(" · ")}</div>
                </li>
              ))}
            </List>
          )}
        </Card>
        <Card>
          <SectionTitle>{t("resources.shipments")}</SectionTitle>
          {d.shipments.length === 0 ? (
            <p className="text-muted">{t("resources.none")}</p>
          ) : (
            <List>
              {d.shipments.map((s) => (
                <li key={s.id}>
                  <TextLink href={`/shipments/${s.id}`}>{s.number}</TextLink> <ShipmentBadge status={s.status} />
                  <div className="text-sm text-muted">{s.request_number}{s.carrier && ` · ${s.carrier}`}</div>
                </li>
              ))}
            </List>
          )}
          {d.can.ship && (
            <p>
              <ButtonLink href="/shipments" variant="secondary">{t("resources.newShipment")}</ButtonLink>
            </p>
          )}
        </Card>
      </CardGrid>

      <SectionTitle>{t("team.title")}</SectionTitle>
      {d.team.length === 0 ? (
        <p className="text-muted">{t("team.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("team.member")}</Th>
              <Th>{t("team.role")}</Th>
              <Th>{t("team.period")}</Th>
              {d.can.contribute && <Th />}
            </Tr>
          </thead>
          <tbody>
            {d.team.map((m) => (
              <Tr key={`${m.user_id}-${m.deployed_from}`}>
                <Td>
                  {m.full_name} {m.active && <Badge tone="ok">{t("team.deployed")}</Badge>}
                </Td>
                <Td>{t(`teamRole.${m.team_role}`)}</Td>
                <Td>{m.deployed_to ? t("team.range", { from: date(m.deployed_from), to: date(m.deployed_to) }) : t("team.since", { from: date(m.deployed_from) })}</Td>
                {d.can.contribute && (
                  <Td>
                    {m.active && (
                      <Button type="button" variant="secondary" size="sm" disabled={pending}
                        onClick={() => void act(async () => {
                          await emergencyApi.release(session, d.id, { user_id: m.user_id, deployed_from: m.deployed_from, deployed_to: new Date().toISOString().slice(0, 10) });
                          return t("team.released", { name: m.full_name });
                        })}
                      >
                        {t("team.release")}
                      </Button>
                    )}
                  </Td>
                )}
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
      {d.can.contribute && options && <DeployForm detail={d} options={options} ctx={session} act={act} pending={pending} />}
    </>
  );
}

function Coverage({ value }: { value: number | null }) {
  const format = useFormatter();
  if (value === null) return <>—</>;
  const tone = value >= 1 ? "ok" : value >= 0.5 ? "warn" : "danger";
  return (
    <span className="inline-flex items-center gap-1.5 whitespace-nowrap">
      <meter className="w-20" min={0} max={1} low={0.5} high={0.99} optimum={1} value={value} />
      <Badge tone={tone}>{format.number(value, { style: "percent" })}</Badge>
    </span>
  );
}

function PhaseCard({ detail: d, ctx, act, pending }: { detail: Detail; ctx: SessionContext; act: Act; pending: boolean }) {
  const t = useTranslations("Emergency");
  const [notes, setNotes] = useState("");
  const move = (to: OperationStatus) => act(async () => {
    await emergencyApi.transition(ctx, d.id, to, to === "CLOTUREE" ? notes.trim() : undefined);
    return t("phase.done", { status: t(`status.${to}`) });
  });
  return (
    <Card>
      <SectionTitle>{t("phase.title")}</SectionTitle>
      <ButtonGroup>
        {d.next_statuses.filter((s) => s !== "CLOTUREE").map((s) => (
          <Button key={s} type="button" variant="secondary" disabled={pending} onClick={() => void move(s)}>
            {t(`phase.to.${s}`)}
          </Button>
        ))}
      </ButtonGroup>
      {d.next_statuses.includes("CLOTUREE") && (
        <FormGrid onSubmit={(e) => { e.preventDefault(); void move("CLOTUREE"); }}>
          <Field className="col-span-full">
            {t("phase.closingNotes")}
            <Textarea required minLength={10} rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} placeholder={t("phase.closingPlaceholder")} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" variant="danger" disabled={pending || notes.trim().length < 10}>{t("phase.close")}</Button>
          </ButtonGroup>
        </FormGrid>
      )}
    </Card>
  );
}

function NeedForm({ detail: d, options, ctx, act, pending }: { detail: Detail; options: EmergencyOptions; ctx: SessionContext; act: Act; pending: boolean }) {
  const t = useTranslations("Emergency.needs");
  const [product, setProduct] = useState("");
  const [quantity, setQuantity] = useState("");
  return (
    <FormGrid
      card
      onSubmit={(e) => {
        e.preventDefault();
        const p = options.products.find((x) => x.id === Number(product));
        void act(async () => {
          await emergencyApi.saveNeed(ctx, d.id, Number(product), parseNumber(quantity));
          return t("saved", { product: p?.code ?? "" });
        }).then((ok) => ok && (setProduct(""), setQuantity("")));
      }}
    >
      <SubTitle className="col-span-full">{t("add")}</SubTitle>
      <Field>
        {t("product")}
        <Select required value={product} onChange={(e) => setProduct(e.target.value)}>
          <option value="">{t("choose")}</option>
          {options.products.map((p) => (
            <option key={p.id} value={p.id}>
              {p.code} · {p.name}
            </option>
          ))}
        </Select>
      </Field>
      <Field>
        {t("needed")}
        <Input required inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} />
      </Field>
      <p className="col-span-full text-sm text-muted">{t("addHint")}</p>
      <ButtonGroup className="col-span-full">
        <Button type="submit" disabled={pending}>{t("submit")}</Button>
      </ButtonGroup>
    </FormGrid>
  );
}

function PreemptForm({ detail: d, ctx, act, pending }: { detail: Detail; ctx: SessionContext; act: Act; pending: boolean }) {
  const t = useTranslations("Emergency.preempt");
  const format = useFormatter();
  const [need, setNeed] = useState(String(d.needs[0].id));
  const chosen: Need | undefined = d.needs.find((n) => n.id === Number(need));
  const [warehouse, setWarehouse] = useState(chosen?.stock[0] ? String(chosen.stock[0].warehouse_id) : "");
  const [quantity, setQuantity] = useState("");
  const stock = chosen?.stock.find((s) => s.warehouse_id === Number(warehouse));
  return (
    <FormGrid
      card
      onSubmit={(e) => {
        e.preventDefault();
        if (!chosen) return;
        void act(async () => {
          const r = await emergencyApi.preempt(ctx, d.id, { warehouse_id: Number(warehouse), product_id: chosen.product.id, quantity: parseNumber(quantity) });
          const held = format.number(Number(r.held), "quantity");
          return r.released_requests.length > 0
            ? t("doneWithRequests", { held, unit: chosen.product.unit_code, requests: r.released_requests.join(", ") })
            : t("done", { held, unit: chosen.product.unit_code });
        }).then((ok) => ok && setQuantity(""));
      }}
    >
      <SubTitle className="col-span-full">{t("title")}</SubTitle>
      <p className="col-span-full text-sm text-muted">{t("intro")}</p>
      <Field>
        {t("product")}
        <Select value={need} onChange={(e) => {
          setNeed(e.target.value);
          const n = d.needs.find((x) => x.id === Number(e.target.value));
          setWarehouse(n?.stock[0] ? String(n.stock[0].warehouse_id) : "");
        }}>
          {d.needs.map((n) => (
            <option key={n.id} value={n.id}>
              {n.product.code} · {n.product.name}
            </option>
          ))}
        </Select>
      </Field>
      <Field>
        {t("warehouse")}
        <Select required value={warehouse} onChange={(e) => setWarehouse(e.target.value)}>
          {chosen?.stock.map((s) => (
            <option key={s.warehouse_id} value={s.warehouse_id}>
              {s.warehouse_code}
            </option>
          ))}
        </Select>
      </Field>
      <Field>
        {t("quantity")}
        <Input required inputMode="decimal" value={quantity} onChange={(e) => setQuantity(e.target.value)} />
      </Field>
      {stock && (
        <p className="col-span-full text-sm">
          {t("capacity", { available: format.number(stock.available, "quantity"), preemptable: format.number(stock.preemptable, "quantity"), unit: chosen?.product.unit_code ?? "" })}
        </p>
      )}
      <ButtonGroup className="col-span-full">
        <Button type="submit" variant="danger" disabled={pending || !warehouse}>{t("submit")}</Button>
      </ButtonGroup>
    </FormGrid>
  );
}

function MobilizeForm({ detail: d, options, ctx, act, pending }: { detail: Detail; options: EmergencyOptions; ctx: SessionContext; act: Act; pending: boolean }) {
  const t = useTranslations("Emergency.mobilize");
  const format = useFormatter();
  const departments = options.departments.filter((x) => x.organization_id === d.organization.id);
  const warehouses = options.warehouses.filter((x) => x.organization_id === d.organization.id);
  const [department, setDepartment] = useState(departments[0] ? String(departments[0].id) : "");
  const [warehouse, setWarehouse] = useState(warehouses[0] ? String(warehouses[0].id) : "");
  const [justification, setJustification] = useState("");
  // Proposition : reste à couvrir de chaque besoin (besoin − déjà demandé).
  const remaining = (n: Need) => Math.max(0, n.qty_needed - n.qty_requested);
  const [lines, setLines] = useState<Record<number, string>>(() =>
    Object.fromEntries(d.needs.map((n) => [n.product.id, remaining(n) > 0 ? String(remaining(n)) : ""])),
  );
  const items = d.needs.map((n) => ({ product_id: n.product.id, qty_requested: lines[n.product.id] ? parseNumber(lines[n.product.id]) : 0 })).filter((i) => i.qty_requested > 0);

  return (
    <FormGrid
      card
      onSubmit={(e) => {
        e.preventDefault();
        void act(async () => {
          const r = await emergencyApi.mobilize(ctx, d.id, {
            department_id: Number(department), preferred_warehouse_id: warehouse ? Number(warehouse) : undefined,
            justification: justification.trim() || undefined, allow_partial: true, items,
          });
          return t("done", { number: r.number });
        });
      }}
    >
      <SectionTitle className="col-span-full">{t("title")}</SectionTitle>
      <p className="col-span-full text-sm text-muted">{t("intro")}</p>
      <Field>
        {t("department")}
        <Select required value={department} onChange={(e) => setDepartment(e.target.value)}>
          {departments.map((x) => (
            <option key={x.id} value={x.id}>
              {x.code} – {x.name}
            </option>
          ))}
        </Select>
      </Field>
      <Field>
        {t("warehouse")}
        <Select value={warehouse} onChange={(e) => setWarehouse(e.target.value)}>
          {warehouses.map((x) => (
            <option key={x.id} value={x.id}>
              {x.code} – {x.name}
            </option>
          ))}
        </Select>
      </Field>
      <Field className="col-span-full">
        {t("justification")}
        <Input maxLength={2000} value={justification} onChange={(e) => setJustification(e.target.value)} placeholder={t("justificationPlaceholder")} />
      </Field>
      {d.needs.length === 0 ? (
        <p className="col-span-full text-muted">{t("noNeeds")}</p>
      ) : (
        <Fieldset layout="line">
          <Legend>{t("items")}</Legend>
          {d.needs.map((n) => (
            <Field className="basis-40" key={n.id}>
              {n.product.code}
              <Input inputMode="decimal" value={lines[n.product.id] ?? ""} onChange={(e) => setLines((l) => ({ ...l, [n.product.id]: e.target.value }))} />
              <span className="text-sm text-muted">{t("remaining", { qty: format.number(remaining(n), "quantity"), unit: n.product.unit_code })}</span>
            </Field>
          ))}
        </Fieldset>
      )}
      <ButtonGroup className="col-span-full">
        <Button type="submit" disabled={pending || items.length === 0 || !department}>{t("submit")}</Button>
      </ButtonGroup>
    </FormGrid>
  );
}

function DeployForm({ detail: d, options, ctx, act, pending }: { detail: Detail; options: EmergencyOptions; ctx: SessionContext; act: Act; pending: boolean }) {
  const t = useTranslations("Emergency");
  const users = options.users.filter((u) => u.organization_id === d.organization.id);
  const [form, setForm] = useState({ user: "", role: "", from: new Date().toISOString().slice(0, 10), to: "" });
  const set = (key: keyof typeof form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }));
  return (
    <FormGrid
      card
      onSubmit={(e) => {
        e.preventDefault();
        const name = users.find((u) => u.id === Number(form.user))?.full_name ?? "";
        void act(async () => {
          await emergencyApi.deploy(ctx, d.id, { user_id: Number(form.user), team_role: form.role as TeamRole, deployed_from: form.from, deployed_to: form.to || null });
          return t("team.saved", { name });
        }).then((ok) => ok && setForm((f) => ({ ...f, user: "", role: "" })));
      }}
    >
      <SubTitle className="col-span-full">{t("team.add")}</SubTitle>
      <Field>
        {t("team.member")}
        <Select required value={form.user} onChange={set("user")}>
          <option value="">{t("needs.choose")}</option>
          {users.map((u) => (
            <option key={u.id} value={u.id}>
              {u.full_name}
            </option>
          ))}
        </Select>
      </Field>
      <Field>
        {t("team.role")}
        <Select required value={form.role} onChange={set("role")}>
          <option value="">{t("needs.choose")}</option>
          {options.team_roles.map((r) => (
            <option key={r} value={r}>
              {t(`teamRole.${r}`)}
            </option>
          ))}
        </Select>
      </Field>
      <Field>
        {t("team.from")}
        <Input type="date" required value={form.from} onChange={set("from")} />
      </Field>
      <Field>
        {t("team.to")}
        <Input type="date" value={form.to} onChange={set("to")} />
      </Field>
      <ButtonGroup className="col-span-full">
        <Button type="submit" disabled={pending}>{t("team.submit")}</Button>
      </ButtonGroup>
    </FormGrid>
  );
}
