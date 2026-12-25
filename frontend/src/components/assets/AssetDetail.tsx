"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { assetsApi, type AssetCondition, type AssetDetail as Detail, type AssetOptions, type DisposalMode } from "@/lib/assets";
import { ApiError } from "@/lib/auth";
import { parseNumber } from "@/lib/procurement";
import { toDate } from "@/lib/date";
import {
  Alerts,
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
import { AssetBadge, AssetNav } from "./AssetNav";
import { QrCode } from "./QrLabel";

type Run = (action: () => Promise<Detail>, message?: (d: Detail) => string) => Promise<boolean>;

/** Fiche d'un équipement : étiquette QR, affectation, retour, transfert, réforme et historique. */
export function AssetDetail({ id }: { id: number }) {
  const t = useTranslations("Assets");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [options, setOptions] = useState<AssetOptions | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    assetsApi.get(ctx, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    assetsApi.options(ctx).then(setOptions).catch(() => undefined);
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
      setNotice(message ? message(updated) : t("actions.done"));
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
        <AssetNav user={session.user} current={null} />
        {error ? <Alerts error={error} /> : <p className="text-muted">{t("loading")}</p>}
      </>
    );
  }

  const d = detail;
  const date = (v: string | null) => (v ? format.dateTime(toDate(v), "short") : "—");

  return (
    <>
      <AssetNav user={session.user} current={null} />
      <p>
        <TextLink href="/assets">← {t("detail.back")}</TextLink>
      </p>
      <PageTitle>
        {d.inventory_number} <AssetBadge status={d.status} />
      </PageTitle>
      <p className="text-muted">{d.designation}</p>

      <CardGrid>
        <Card>
          <SectionTitle>{t("detail.facts")}</SectionTitle>
          <Facts>
            <Fact label={t("detail.category")}>{d.category.name}</Fact>
            <Fact label={t("detail.site")}>
              {d.site.code} – {d.site.name}
            </Fact>
            {d.department && <Fact label={t("detail.department")}>{d.department.name}</Fact>}
            {d.location_detail && <Fact label={t("detail.location")}>{d.location_detail}</Fact>}
            <Fact label={t("detail.brandModel")}>{[d.brand, d.model].filter(Boolean).join(" ") || "—"}</Fact>
            <Fact label={t("detail.serial")}>{d.serial_number ?? "—"}</Fact>
            <Fact label={t("detail.condition")}>{t(`condition.${d.condition}`)}</Fact>
            <Fact label={t("detail.acquired")}>{date(d.acquisition_date)}</Fact>
            <Fact label={t("detail.value")}>
              {d.acquisition_value === null ? "—" : format.number(d.acquisition_value, { style: "currency", currency: d.currency })}
            </Fact>
            {d.funding_source && <Fact label={t("detail.funding")}>{d.funding_source}</Fact>}
            {d.warranty_end && <Fact label={t("detail.warranty")}>{date(d.warranty_end)}</Fact>}
          </Facts>
          <ButtonGroup>
            {d.can.edit && (
              <ButtonLink href={`/assets/${d.id}/edit`} variant="secondary">
                {t("detail.edit")}
              </ButtonLink>
            )}
            {(d.status === "DISPONIBLE" || d.status === "AFFECTE") && session.user.modules.some((m) => m.code === "MNT") && (
              <ButtonLink href={`/maintenance/new?asset=${d.id}`} variant="secondary">
                {t("detail.reportBreakdown")}
              </ButtonLink>
            )}
          </ButtonGroup>
        </Card>

        <Card data-print-label className="print:border-0">
          <SectionTitle className="print:hidden">{t("detail.label")}</SectionTitle>
          <div className="flex items-center gap-3">
            <QrCode value={d.qr_payload} label={t("detail.qrAlt", { number: d.inventory_number })} />
            <div>
              <strong>{d.inventory_number}</strong>
              <div className="text-sm">{d.designation}</div>
              <div className="text-sm text-muted">{d.organization.code} · {d.site.code}</div>
            </div>
          </div>
          <p className="text-sm text-muted print:hidden">{t("detail.labelHint")}</p>
          <Button type="button" variant="secondary" className="print:hidden" onClick={() => window.print()}>
            {t("detail.print")}
          </Button>
        </Card>

        <Card>
          <SectionTitle>{t("detail.currentAssignment")}</SectionTitle>
          {d.current_assignment ? (
            <p>
              <strong>{[d.current_assignment.assignee?.full_name, d.current_assignment.department?.name].filter(Boolean).join(" · ")}</strong>
              <br />
              <span className="text-sm text-muted">
                {t("detail.document", { number: d.current_assignment.document_number })} · {t("detail.since", { date: date(d.current_assignment.assigned_at) })}
              </span>
            </p>
          ) : (
            <p className="text-muted">{t("detail.noAssignment")}</p>
          )}
          {d.disposal && (
            <>
              <SubTitle>{t("detail.disposal")}</SubTitle>
              <p>
                <strong>{t("detail.pv", { number: d.disposal.pv_number })}</strong> · {t(`disposalMode.${d.disposal.disposal_mode}`)}
                <br />
                {d.disposal.reason}
                <br />
                <span className="text-sm text-muted">
                  {t("detail.proposedBy", { name: d.disposal.proposed_by })}
                  {d.disposal.approved_by && ` · ${t("detail.approvedBy", { name: d.disposal.approved_by, date: date(d.disposal.approved_at) })}`}
                </span>
              </p>
              {!d.disposal.approved_by && <p className="text-sm text-muted">{t("detail.awaitingDecision")}</p>}
            </>
          )}
          {d.status === "REFORME" && <p className="text-sm text-muted">{t("detail.reformed")}</p>}
        </Card>
      </CardGrid>

      <Alerts notice={notice} error={error} />
      <Actions detail={d} ctx={session} options={options} run={run} pending={pending} />

      <SectionTitle>{t("detail.assignments")}</SectionTitle>
      {d.assignments.length === 0 ? (
        <p className="text-muted">{t("detail.noAssignment")}</p>
      ) : (
        <List>
          {d.assignments.map((a) => (
            <li key={a.id}>
              <strong>{a.document_number}</strong> · {[a.assignee?.full_name, a.department?.name].filter(Boolean).join(" · ")} ·{" "}
              {t("detail.since", { date: date(a.assigned_at) })}
              {a.returned_at && ` · ${t("detail.returned", { date: date(a.returned_at), condition: a.return_condition ? t(`condition.${a.return_condition}`) : "—" })}`}
              <div className="text-sm text-muted">{t("detail.by", { name: a.assigned_by })}</div>
            </li>
          ))}
        </List>
      )}

      <SectionTitle>{t("detail.events")}</SectionTitle>
      <List>
        {d.events.map((e, n) => (
          <li key={n}>
            <strong>{t(`event.${e.type}`)}</strong>
            {e.to_status && e.from_status !== e.to_status && ` · ${t(`status.${e.to_status}`)}`} · {format.dateTime(new Date(e.at), "withTime")}
            <div className="text-sm text-muted">{t("detail.by", { name: e.by })}</div>
          </li>
        ))}
      </List>
    </>
  );
}

type ActionProps = { detail: Detail; ctx: SessionContext; options: AssetOptions | null; run: Run; pending: boolean };

function Actions({ detail: d, ctx, options, run, pending }: ActionProps) {
  const t = useTranslations("Assets");
  const [assignee, setAssignee] = useState("");
  const [department, setDepartment] = useState("");
  const [note, setNote] = useState("");
  const [condition, setCondition] = useState<AssetCondition>("BON");
  const [site, setSite] = useState("");
  const [reason, setReason] = useState("");
  const [mode, setMode] = useState<DisposalMode>("DESTRUCTION");
  const [residual, setResidual] = useState("");
  const [comment, setComment] = useState("");
  const c = d.can;
  if (!c.assign && !c.return && !c.transfer && !c.dispose && !c.decide_disposal) return null;

  const users = options?.users.filter((u) => u.organization_id === d.organization.id) ?? [];
  const departments = options?.departments.filter((x) => x.organization_id === d.organization.id) ?? [];
  const sites = options?.sites.filter((s) => s.manage && s.organization_id === d.organization.id && s.id !== d.site.id) ?? [];

  return (
    <Card>
      <SectionTitle>{t("actions.title")}</SectionTitle>

      {c.assign && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            void run(
              () => assetsApi.assign(ctx, d.id, {
                assignee_user_id: assignee ? Number(assignee) : null, department_id: department ? Number(department) : null, note: note.trim() || undefined,
              }),
              (u) => t("actions.assigned", { number: u.current_assignment?.document_number ?? "" }),
            );
          }}
        >
          <SubTitle className="col-span-full">{t("actions.assign")}</SubTitle>
          <Field>
            {t("actions.assignee")}
            <Select value={assignee} onChange={(e) => setAssignee(e.target.value)}>
              <option value="">{t("actions.nobody")}</option>
              {users.map((u) => (
                <option key={u.id} value={u.id}>
                  {u.full_name}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("actions.department")}
            <Select value={department} onChange={(e) => setDepartment(e.target.value)}>
              <option value="">{t("actions.nobody")}</option>
              {departments.map((x) => (
                <option key={x.id} value={x.id}>
                  {x.code} – {x.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field className="col-span-full">
            {t("actions.note")}
            <Input value={note} onChange={(e) => setNote(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending || (!assignee && !department)}>
              {t("actions.confirmAssign")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}

      {c.return && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => assetsApi.returnAsset(ctx, d.id, condition, note.trim() || undefined));
          }}
        >
          <SubTitle className="col-span-full">{t("actions.return")}</SubTitle>
          <Field>
            {t("actions.returnCondition")}
            <Select value={condition} onChange={(e) => setCondition(e.target.value as AssetCondition)}>
              {(options?.conditions ?? ["BON"]).map((x) => (
                <option key={x} value={x}>
                  {t(`condition.${x}`)}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("actions.note")}
            <Input value={note} onChange={(e) => setNote(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending}>
              {t("actions.confirmReturn")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}

      {c.transfer && sites.length > 0 && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => assetsApi.transfer(ctx, d.id, { site_id: Number(site) }));
          }}
        >
          <SubTitle className="col-span-full">{t("actions.transfer")}</SubTitle>
          <Field>
            {t("actions.targetSite")}
            <Select required value={site} onChange={(e) => setSite(e.target.value)}>
              <option value="" />
              {sites.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.code} – {s.name}
                </option>
              ))}
            </Select>
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" variant="secondary" disabled={pending || !site}>
              {t("actions.confirmTransfer")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}

      {c.dispose && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => assetsApi.proposeDisposal(ctx, d.id, {
              reason: reason.trim(), disposal_mode: mode, residual_value: residual.trim() ? parseNumber(residual) : null,
            }));
          }}
        >
          <SubTitle className="col-span-full">{t("actions.dispose")}</SubTitle>
          <Field className="col-span-full">
            {t("actions.reason")}
            <Input required minLength={5} value={reason} onChange={(e) => setReason(e.target.value)} />
          </Field>
          <Field>
            {t("actions.mode")}
            <Select value={mode} onChange={(e) => setMode(e.target.value as DisposalMode)}>
              {(options?.disposal_modes ?? ["DESTRUCTION"]).map((x) => (
                <option key={x} value={x}>
                  {t(`disposalMode.${x}`)}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("actions.residual")}
            <Input value={residual} onChange={(e) => setResidual(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" variant="secondary" disabled={pending || reason.trim().length < 5}>
              {t("actions.confirmDispose")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}

      {c.decide_disposal && (
        <FormGrid as="div">
          <SubTitle className="col-span-full">{t("actions.decide")}</SubTitle>
          <Field className="col-span-full">
            {t("actions.comment")}
            <Input value={comment} onChange={(e) => setComment(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button
              type="button"
              disabled={pending}
              onClick={() => run(() => assetsApi.decideDisposal(ctx, d.id, "APPROUVE", comment.trim() || undefined), () => t("actions.reformedDone"))}
            >
              {t("actions.approve")}
            </Button>
            <Button
              type="button"
              variant="secondary"
              disabled={pending || comment.trim().length < 3}
              onClick={() => run(() => assetsApi.decideDisposal(ctx, d.id, "REJETE", comment.trim()))}
            >
              {t("actions.reject")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
    </Card>
  );
}
