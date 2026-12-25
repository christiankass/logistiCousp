"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { emergencyApi, type Report } from "@/lib/emergency";
import {
  Alerts,
  Button,
  ButtonGroup,
  Card,
  CardGrid,
  Fact,
  Facts,
  List,
  PageTitle,
  SectionTitle,
  StatCard,
  Table,
  Td,
  TextLink,
  Th,
  Tr,
} from "../ui";
import { useSession } from "../useSession";
import { EmergencyNav, OperationBadge } from "./EmergencyNav";

/** Bilan de fin d'intervention, imprimable (RG-51). */
export function OperationReport({ id }: { id: number }) {
  const t = useTranslations("Emergency");
  const format = useFormatter();
  const ctx = useSession();
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    emergencyApi.report(ctx, id).then(setReport).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, id, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  if (report === null) {
    return (
      <>
        <EmergencyNav user={ctx.user} current={null} />
        {error ? <Alerts error={error} /> : <p className="text-muted">{t("loading")}</p>}
      </>
    );
  }
  const r = report;
  const o = r.operation;
  const qty = (v: number) => format.number(v, "quantity");

  return (
    <>
      <div className="space-y-4 print:hidden">
        <EmergencyNav user={ctx.user} current={null} />
        <ButtonGroup>
          <TextLink href={`/emergencies/${id}`}>← {t("report.back")}</TextLink>
          <Button type="button" variant="secondary" size="sm" onClick={() => window.print()}>{t("report.print")}</Button>
        </ButtonGroup>
      </div>
      <PageTitle>
        {t("report.title", { code: o.code })} <OperationBadge status={o.status} />
      </PageTitle>
      <p className="text-muted">{o.name}</p>
      <Card as="div">
        <Facts>
          <Fact label={t("detail.hazard")}>{t(`hazard.${o.hazard}`)}</Fact>
          <Fact label={t("detail.province")}>{o.province.name}</Fact>
          <Fact label={t("detail.coordinator")}>{o.coordinator.full_name}</Fact>
          <Fact label={t("report.period")}>
            {o.ended_at
              ? format.dateTimeRange(new Date(o.started_at), new Date(o.ended_at), "short")
              : t("team.since", { from: format.dateTime(new Date(o.started_at), "short") })}
          </Fact>
          <Fact label={t("report.generated")}>{format.dateTime(new Date(r.generated_at), "withTime")}</Fact>
        </Facts>
      </Card>
      <CardGrid dense>
        <StatCard label={t("report.requests")} value={format.number(r.requests.count)} />
        <StatCard label={t("report.stockValue")} value={format.number(r.stock_value_shipped, "usd")} />
        <StatCard label={t("report.missions")} value={format.number(r.missions.count)}>
          <p className="text-sm">{t("report.distance", { km: format.number(r.missions.distance_km) })}</p>
        </StatCard>
        <StatCard label={t("report.team")} value={format.number(r.team.people)}>
          <p className="text-sm">{t("report.personDays", { days: r.team.person_days })}</p>
        </StatCard>
      </CardGrid>
      <SectionTitle>{t("report.needs")}</SectionTitle>
      <Table>
        <thead>
          <Tr>
            <Th>{t("needs.product")}</Th>
            <Th align="right">{t("needs.needed")}</Th>
            <Th align="right">{t("needs.requested")}</Th>
            <Th align="right">{t("needs.approved")}</Th>
            <Th align="right">{t("needs.shipped")}</Th>
            <Th align="right">{t("needs.coverage")}</Th>
          </Tr>
        </thead>
        <tbody>
          {r.needs.map((n) => (
            <Tr key={n.id}>
              <Td>
                {n.product.code} · {n.product.name}
              </Td>
              <Td align="right">{qty(n.qty_needed)} {n.product.unit_code}</Td>
              <Td align="right">{qty(n.qty_requested)}</Td>
              <Td align="right">{qty(n.qty_approved)}</Td>
              <Td align="right">{qty(n.qty_shipped)}</Td>
              <Td align="right">{n.coverage === null ? "—" : format.number(n.coverage, { style: "percent" })}</Td>
            </Tr>
          ))}
        </tbody>
      </Table>
      <CardGrid>
        <Card>
          <SectionTitle>{t("report.fuel")}</SectionTitle>
          {r.missions.fuel.length === 0 ? (
            <p className="text-muted">{t("resources.none")}</p>
          ) : (
            <List>
              {r.missions.fuel.map((f) => (
                <li key={f.currency}>
                  {t("report.fuelLine", { liters: format.number(f.liters), cost: format.number(f.cost, { style: "currency", currency: f.currency }) })}
                </li>
              ))}
            </List>
          )}
        </Card>
        <Card>
          <SectionTitle>{t("report.shipments")}</SectionTitle>
          {Object.keys(r.shipments).length === 0 ? (
            <p className="text-muted">{t("resources.none")}</p>
          ) : (
            <List>
              {Object.entries(r.shipments).map(([status, n]) => (
                <li key={status}>
                  {t(`shipmentStatus.${status as "LIVREE"}`)} : {n}
                </li>
              ))}
            </List>
          )}
        </Card>
      </CardGrid>
      {o.closing_notes && (
        <>
          <SectionTitle>{t("detail.closingNotes")}</SectionTitle>
          <Card as="p">{o.closing_notes}</Card>
        </>
      )}
    </>
  );
}
