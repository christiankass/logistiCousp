"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { itApi, type ItOverview as Overview } from "@/lib/it";
import { toDate } from "@/lib/date";
import { Alerts, Badge, ButtonGroup, ButtonLink, Card, CardGrid, List, PageTitle, SectionTitle, StatCard, Table, Td, TextLink, Th, Tr } from "../ui";
import { hasCapability, useSession } from "../useSession";
import { ExpiryBadge, ItNav } from "./ItNav";

const renewalHref = { license: "/it/licenses", contract: "/it/contracts", warranty: "/it/equipment" } as const;

/** Vue d'ensemble du parc : chiffres clés, renouvellements à prévoir, pannes en cours, répartition par type. */
export function ItOverview() {
  const t = useTranslations("It");
  const tm = useTranslations("Maintenance");
  const format = useFormatter();
  const ctx = useSession();
  const [data, setData] = useState<Overview | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    itApi.overview(ctx).then(setData).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;
  const date = (v: string) => format.dateTime(toDate(v), "short");
  const down = (data?.equipment.by_status.EN_PANNE ?? 0) + (data?.equipment.by_status.EN_REPARATION ?? 0);

  return (
    <>
      <ItNav user={session.user} current="overview" />
      <header className="space-y-1">
        <PageTitle>{t("overview.title")}</PageTitle>
        <p className="text-muted">{t("overview.intro")}</p>
      </header>
      <Alerts error={error} />
      {data === null ? (
        !error && <p className="text-muted">{t("loading")}</p>
      ) : (
        <div className="space-y-6">
          <CardGrid dense>
            <Kpi label={t("overview.kpi.equipment")} value={data.equipment.total} href="/it/equipment"
              hint={t("overview.kpi.assigned", { n: data.equipment.by_status.AFFECTE ?? 0 })} />
            <Kpi label={t("overview.kpi.workstations")} value={data.equipment.workstations} href="/it/equipment?view=workstations" />
            <Kpi label={t("overview.kpi.infrastructure")} value={data.equipment.infrastructure} href="/it/equipment?view=infrastructure" />
            <Kpi label={t("overview.kpi.down")} value={down} href="/it/equipment?view=down" tone={down > 0 ? "danger" : undefined}
              hint={t("overview.kpi.openTickets", { n: data.open_tickets })} />
            <Kpi label={t("overview.kpi.seats")} value={`${data.licenses.seats_used} / ${data.licenses.seats}`} href="/it/licenses"
              hint={t("overview.kpi.licenses", { n: data.licenses.active })} />
            <Kpi label={t("overview.kpi.contracts")} value={data.contracts_active} href="/it/contracts" />
          </CardGrid>

          <Card>
            <div className="flex items-baseline justify-between gap-4">
              <SectionTitle>{t("overview.renewals", { days: data.alert_days })}</SectionTitle>
            </div>
            {data.renewals.length === 0 ? (
              <p className="text-muted">{t("overview.noRenewal")}</p>
            ) : (
              <Table plain>
                <thead>
                  <Tr>
                    <Th>{t("overview.what")}</Th>
                    <Th>{t("overview.item")}</Th>
                    <Th>{t("overview.due")}</Th>
                    <Th>{t("overview.state")}</Th>
                  </Tr>
                </thead>
                <tbody>
                  {data.renewals.map((r) => (
                    <Tr key={`${r.kind}-${r.id}`}>
                      <Td>{t(`overview.kind.${r.kind}`)}</Td>
                      <Td>
                        <TextLink href={`${renewalHref[r.kind]}/${r.id}`}>
                          <strong>{r.label}</strong>
                        </TextLink>
                        <div className="text-xs text-muted">{r.number}</div>
                      </Td>
                      <Td className="whitespace-nowrap">{date(r.date)}</Td>
                      <Td>
                        <ExpiryBadge expiry={r.expiry} />
                      </Td>
                    </Tr>
                  ))}
                </tbody>
              </Table>
            )}
          </Card>

          <CardGrid>
            <Card>
              <SectionTitle>{t("overview.faults")}</SectionTitle>
              {data.tickets.length === 0 ? (
                <p className="text-muted">{t("overview.noFault")}</p>
              ) : (
                <List>
                  {data.tickets.map((k) => (
                    <li key={k.id}>
                      <TextLink href={`/maintenance/${k.id}`}>
                        <strong>{k.number}</strong>
                      </TextLink>{" "}
                      <Badge tone={k.priority === "CRITIQUE" ? "danger" : k.priority === "HAUTE" ? "warn" : undefined}>{tm(`priority.${k.priority}`)}</Badge>{" "}
                      <Badge>{tm(`status.${k.status}`)}</Badge>
                      <div>
                        <TextLink href={`/it/equipment/${k.asset.id}`}>{k.asset.hostname ?? k.asset.inventory_number}</TextLink> · {k.asset.designation}
                      </div>
                      <div className="text-sm text-muted">{k.description}</div>
                    </li>
                  ))}
                </List>
              )}
              {session.user.modules.some((m) => m.code === "MNT") && (
                <p>
                  <ButtonLink href="/maintenance/new" variant="secondary">
                    {t("overview.reportFault")}
                  </ButtonLink>
                </p>
              )}
            </Card>

            <Card>
              <SectionTitle>{t("overview.byType")}</SectionTitle>
              {data.equipment.by_type.length === 0 ? (
                <p className="text-muted">{t("equipment.empty")}</p>
              ) : (
                <Table plain>
                  <tbody>
                    {data.equipment.by_type.map((r) => (
                      <Tr key={r.it_type}>
                        <Td>
                          <TextLink href={`/it/equipment?it_type=${r.it_type}`}>{t(`type.${r.it_type}`)}</TextLink>
                        </Td>
                        <Td align="center" className="font-semibold">{r.count}</Td>
                      </Tr>
                    ))}
                  </tbody>
                </Table>
              )}
              {data.can.manage && (
                <ButtonGroup>
                  <ButtonLink href="/it/equipment/new">
                    {t("nav.new")}
                  </ButtonLink>
                  {session.user.modules.some((m) => m.code === "ACH") && hasCapability(session.user, "purchase.create") && (
                    <ButtonLink href="/procurement/new" variant="secondary">
                      {t("overview.purchase")}
                    </ButtonLink>
                  )}
                </ButtonGroup>
              )}
            </Card>
          </CardGrid>
        </div>
      )}
    </>
  );
}

function Kpi({ label, value, hint, href, tone }: { label: string; value: number | string; hint?: string; href: string; tone?: "danger" }) {
  return (
    <StatCard label={label} value={<TextLink href={href} className={tone === "danger" ? "text-danger" : undefined}>{value}</TextLink>}>
      {hint && <p className="text-sm text-muted">{hint}</p>}
    </StatCard>
  );
}
