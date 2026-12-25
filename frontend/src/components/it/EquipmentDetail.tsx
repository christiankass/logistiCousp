"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import type { AssetCondition } from "@/lib/assets";
import { ApiError } from "@/lib/auth";
import { itApi, type EquipmentDetail as Detail, type ItOptions } from "@/lib/it";
import { toDate } from "@/lib/date";
import { AssetBadge } from "../assets/AssetNav";
import { QrCode } from "../assets/QrLabel";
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
  FormGrid,
  Input,
  List,
  PageTitle,
  SectionTitle,
  Select,
  SubTitle,
  TextLink,
} from "../ui";
import { useSession, type SessionContext } from "../useSession";
import { CriticalityBadge, ItNav } from "./ItNav";

type Run = (action: () => Promise<Detail>, message?: (d: Detail) => string) => Promise<boolean>;

/** Fiche d'un matériel informatique : technique, attribution, licences installées, contrats, pannes. */
export function EquipmentDetail({ id }: { id: number }) {
  const t = useTranslations("It");
  const ta = useTranslations("Assets");
  const tm = useTranslations("Maintenance");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [options, setOptions] = useState<ItOptions | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    itApi.getEquipment(ctx, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    itApi.options(ctx).then(setOptions).catch(() => undefined);
  }, [ctx, id, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;

  const run: Run = async (action, message) => {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      const updated = await action();
      setDetail(updated);
      setNotice(message ? message(updated) : t("detail.done"));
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
        <ItNav user={session.user} current={null} />
        {error ? <Alerts error={error} /> : <p className="text-muted">{t("loading")}</p>}
      </>
    );
  }

  const d = detail;
  const date = (v: string | null) => (v ? format.dateTime(toDate(v), "short") : "—");
  const size = (gb: number) => (gb >= 1000 ? t("detail.tb", { n: format.number(gb / 1000, { maximumFractionDigits: 1 }) }) : t("detail.gb", { n: format.number(gb) }));
  const warrantyOver = d.warranty_end !== null && d.warranty_end < new Date().toISOString().slice(0, 10);

  return (
    <>
      <ItNav user={session.user} current={null} />
      <p>
        <TextLink href="/it/equipment">← {t("detail.back")}</TextLink>
      </p>
      <PageTitle>
        {d.hostname ?? d.designation} <AssetBadge status={d.status} /> <CriticalityBadge value={d.criticality} />
      </PageTitle>
      <p className="text-muted">
        {t(`type.${d.it_type}`)} · {d.designation} · {d.inventory_number}
      </p>

      <div className="space-y-6">
      <CardGrid>
        <Card>
          <SectionTitle>{t("detail.technical")}</SectionTitle>
          <Facts>
            <Fact label={t("form.hostname")}>{d.hostname ?? "—"}</Fact>
            <Fact label={t("form.ip")}>{d.ip_address ?? "—"}</Fact>
            {d.mac_address && <Fact label={t("form.mac")}>{d.mac_address}</Fact>}
            <Fact label={t("form.os")}>{d.operating_system ?? "—"}</Fact>
            {d.processor && <Fact label={t("form.cpu")}>{d.processor}</Fact>}
            {d.ram_gb !== null && <Fact label={t("detail.ram")}>{size(d.ram_gb)}</Fact>}
            {d.storage_gb !== null && <Fact label={t("detail.storage")}>{size(d.storage_gb)}</Fact>}
            <Fact label={t("detail.brandModel")}>{[d.brand, d.model].filter(Boolean).join(" ") || "—"}</Fact>
            <Fact label={t("form.serial")}>{d.serial_number ?? "—"}</Fact>
            <Fact label={t("detail.site")}>
              {d.site.code} – {d.site.name}
            </Fact>
            {d.rack_location && <Fact label={t("form.rack")}>{d.rack_location}</Fact>}
            {d.location_detail && <Fact label={t("form.location")}>{d.location_detail}</Fact>}
            {d.department && <Fact label={t("form.department")}>{d.department.name}</Fact>}
          </Facts>
          {d.notes && <p className="text-sm">{d.notes}</p>}
          <ButtonGroup>
            {d.can.edit && (
              <ButtonLink href={`/it/equipment/${d.id}/edit`} variant="secondary">
                {t("detail.edit")}
              </ButtonLink>
            )}
            {d.can.report && (
              <ButtonLink href={`/maintenance/new?asset=${d.id}`} variant="secondary">
                {t("detail.reportFault")}
              </ButtonLink>
            )}
          </ButtonGroup>
        </Card>

        <Card>
          <SectionTitle>{t("detail.acquisition")}</SectionTitle>
          <Facts>
            <Fact label={t("form.purchaseOrder")}>
              {d.purchase_order ? (
                <TextLink href={`/procurement/orders/${d.purchase_order.id}`}>
                  {d.purchase_order.number}
                  {d.purchase_order.supplier && ` – ${d.purchase_order.supplier}`}
                </TextLink>
              ) : (
                "—"
              )}
            </Fact>
            <Fact label={t("form.acquisitionDate")}>{date(d.acquisition_date)}</Fact>
            <Fact label={t("form.acquisitionValue")}>
              {d.acquisition_value === null ? "—" : format.number(d.acquisition_value, { style: "currency", currency: d.currency })}
            </Fact>
            {d.funding_source && <Fact label={t("form.funding")}>{d.funding_source}</Fact>}
            <Fact label={t("form.warranty")}>
              {date(d.warranty_end)} {warrantyOver && <Badge tone="danger">{t("expiry.expired")}</Badge>}
            </Fact>
            <Fact label={t("form.condition")}>{ta(`condition.${d.condition}`)}</Fact>
          </Facts>
          <div className="flex items-center gap-3">
            <QrCode value={d.qr_payload} label={ta("detail.qrAlt", { number: d.inventory_number })} size={96} />
            <p className="text-sm">
              {t("detail.assetSheet")}{" "}
              <TextLink href={`/assets/${d.id}`}>{d.inventory_number}</TextLink>
            </p>
          </div>
        </Card>

        <Card>
          <SectionTitle>{t("detail.assignment")}</SectionTitle>
          {d.current_assignment ? (
            <p>
              <strong>{[d.current_assignment.assignee?.full_name, d.current_assignment.department?.name].filter(Boolean).join(" · ")}</strong>
              <br />
              <span className="text-sm text-muted">
                {ta("detail.document", { number: d.current_assignment.document_number })} ·{" "}
                {ta("detail.since", { date: date(d.current_assignment.assigned_at) })}
              </span>
            </p>
          ) : (
            <p className="text-muted">{t("detail.notAssigned")}</p>
          )}
          <Alerts notice={notice} error={error} />
          <Actions detail={d} ctx={session} options={options} run={run} pending={pending} />
        </Card>
      </CardGrid>

      <CardGrid>
        <Card>
          <SectionTitle>{t("detail.licenses")}</SectionTitle>
          {d.licenses.length === 0 ? (
            <p className="text-muted">{t("detail.noLicense")}</p>
          ) : (
            <List>
              {d.licenses.map((l) => (
                <li key={l.id}>
                  <TextLink href={`/it/licenses/${l.id}`}>
                    <strong>{l.name}</strong>
                  </TextLink>
                  {l.version && ` ${l.version}`}
                  <div className="text-sm text-muted">
                    {l.number} · {l.valid_to ? t("detail.until", { date: date(l.valid_to) }) : t("expiry.none")}
                  </div>
                </li>
              ))}
            </List>
          )}
          {d.can.manage_licenses && (
            <p className="text-sm">
              <TextLink href="/it/licenses">{t("detail.manageLicenses")}</TextLink>
            </p>
          )}
        </Card>

        <Card>
          <SectionTitle>{t("detail.contracts")}</SectionTitle>
          {d.contracts.length === 0 ? (
            <p className="text-muted">{t("detail.noContract")}</p>
          ) : (
            <List>
              {d.contracts.map((c) => (
                <li key={c.id}>
                  <TextLink href={`/it/contracts/${c.id}`}>
                    <strong>{c.title}</strong>
                  </TextLink>
                  <div className="text-sm text-muted">
                    {t(`contractType.${c.contract_type}`)} · {c.supplier ?? "—"} · {t("detail.until", { date: date(c.end_date) })}
                  </div>
                  {c.service_level && <div className="text-sm">{c.service_level}</div>}
                </li>
              ))}
            </List>
          )}
        </Card>

        <Card>
          <SectionTitle>{t("detail.tickets")}</SectionTitle>
          {d.tickets.length === 0 ? (
            <p className="text-muted">{t("detail.noTicket")}</p>
          ) : (
            <List>
              {d.tickets.map((k) => (
                <li key={k.id}>
                  <TextLink href={`/maintenance/${k.id}`}>
                    <strong>{k.number}</strong>
                  </TextLink>{" "}
                  <Badge>{tm(`status.${k.status}`)}</Badge>
                  <div className="text-sm">{k.description}</div>
                  <div className="text-sm text-muted">
                    {format.dateTime(new Date(k.created_at), "short")}
                    {k.technician && ` · ${k.technician}`}
                  </div>
                </li>
              ))}
            </List>
          )}
        </Card>
      </CardGrid>

      </div>

      <SectionTitle>{t("detail.history")}</SectionTitle>
      {d.assignments.length === 0 ? (
        <p className="text-muted">{t("detail.neverAssigned")}</p>
      ) : (
        <List>
          {d.assignments.map((a) => (
            <li key={a.id}>
              <strong>{a.document_number}</strong> · {[a.assignee?.full_name, a.department?.name].filter(Boolean).join(" · ")} ·{" "}
              {ta("detail.since", { date: date(a.assigned_at) })}
              {a.returned_at && ` · ${ta("detail.returned", { date: date(a.returned_at), condition: a.return_condition ? ta(`condition.${a.return_condition}`) : "—" })}`}
              <div className="text-sm text-muted">{ta("detail.by", { name: a.assigned_by })}</div>
            </li>
          ))}
        </List>
      )}
    </>
  );
}

type ActionProps = { detail: Detail; ctx: SessionContext; options: ItOptions | null; run: Run; pending: boolean };

/** Attribuer le matériel à un agent (bon d'affectation) ou enregistrer son retour. */
function Actions({ detail: d, ctx, options, run, pending }: ActionProps) {
  const t = useTranslations("It");
  const ta = useTranslations("Assets");
  const [assignee, setAssignee] = useState("");
  const [department, setDepartment] = useState("");
  const [note, setNote] = useState("");
  const [condition, setCondition] = useState<AssetCondition>("BON");
  if (!d.can.assign && !d.can.return) return null;
  const users = options?.users.filter((u) => u.organization_id === d.organization.id) ?? [];
  const departments = options?.departments.filter((x) => x.organization_id === d.organization.id) ?? [];

  if (d.can.assign) {
    return (
      <FormGrid
        onSubmit={(e) => {
          e.preventDefault();
          void run(
            () => itApi.assign(ctx, d.id, { assignee_user_id: assignee ? Number(assignee) : null, department_id: department ? Number(department) : null, note: note.trim() || undefined }),
            (u) => t("detail.assigned", { number: u.current_assignment?.document_number ?? "" }),
          );
        }}
      >
        <SubTitle className="col-span-full">{t("detail.assign")}</SubTitle>
        <Field>
          {t("detail.agent")}
          <Select value={assignee} onChange={(e) => setAssignee(e.target.value)}>
            <option value="">{ta("actions.nobody")}</option>
            {users.map((u) => (
              <option key={u.id} value={u.id}>
                {u.full_name}
              </option>
            ))}
          </Select>
        </Field>
        <Field>
          {t("form.department")}
          <Select value={department} onChange={(e) => setDepartment(e.target.value)}>
            <option value="">{ta("actions.nobody")}</option>
            {departments.map((x) => (
              <option key={x.id} value={x.id}>
                {x.code} – {x.name}
              </option>
            ))}
          </Select>
        </Field>
        <Field className="col-span-full">
          {ta("actions.note")}
          <Input value={note} onChange={(e) => setNote(e.target.value)} />
        </Field>
        <ButtonGroup className="col-span-full">
          <Button type="submit" disabled={pending || (!assignee && !department)}>
            {ta("actions.confirmAssign")}
          </Button>
        </ButtonGroup>
      </FormGrid>
    );
  }

  return (
    <FormGrid
      onSubmit={(e) => {
        e.preventDefault();
        void run(() => itApi.returnEquipment(ctx, d.id, condition, note.trim() || undefined), () => t("detail.returnedDone"));
      }}
    >
      <SubTitle className="col-span-full">{ta("actions.return")}</SubTitle>
      <Field>
        {ta("actions.returnCondition")}
        <Select value={condition} onChange={(e) => setCondition(e.target.value as AssetCondition)}>
          {(options?.conditions ?? ["BON"]).map((x) => (
            <option key={x} value={x}>
              {ta(`condition.${x}`)}
            </option>
          ))}
        </Select>
      </Field>
      <Field>
        {ta("actions.note")}
        <Input value={note} onChange={(e) => setNote(e.target.value)} />
      </Field>
      <ButtonGroup className="col-span-full">
        <Button type="submit" disabled={pending}>
          {ta("actions.confirmReturn")}
        </Button>
      </ButtonGroup>
    </FormGrid>
  );
}
