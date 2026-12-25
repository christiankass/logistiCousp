"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { OPERATION_STATUSES, emergencyApi, type OperationSummary } from "@/lib/emergency";
import { Alerts, Card, CardGrid, Field, FilterBar, PageTitle, SectionTitle, Select, TextLink } from "../ui";
import { useSession } from "../useSession";
import { EmergencyNav, OperationBadge } from "./EmergencyNav";

/** Opérations d'urgence : en cours d'abord. */
export function OperationList() {
  const t = useTranslations("Emergency");
  const format = useFormatter();
  const ctx = useSession();
  const [status, setStatus] = useState("OPEN");
  const [rows, setRows] = useState<OperationSummary[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    emergencyApi
      .list(ctx, { status })
      .then((r) => setRows(r.data))
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, status, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;

  return (
    <>
      <EmergencyNav user={ctx.user} current="operations" />
      <PageTitle>{t("list.title")}</PageTitle>
      <p className="text-muted">{t("list.intro")}</p>
      <FilterBar>
        <Field>
          {t("list.statusFilter")}
          <Select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="OPEN">{t("list.open")}</option>
            <option value="">{t("list.allStatuses")}</option>
            {OPERATION_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`status.${s}`)}
              </option>
            ))}
          </Select>
        </Field>
      </FilterBar>
      <Alerts error={error} />
      {rows === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("list.empty")}</p>
      ) : (
        <CardGrid>
          {rows.map((o) => (
            <Card key={o.id}>
              <SectionTitle>
                <TextLink href={`/emergencies/${o.id}`}>{o.code}</TextLink> <OperationBadge status={o.status} />
              </SectionTitle>
              <p>
                <strong>{o.name}</strong>
              </p>
              <p className="text-sm text-muted">
                {t(`hazard.${o.hazard}`)} · {o.province.name} · {t("list.since", { date: format.dateTime(new Date(o.started_at), "short") })}
              </p>
              <p className="text-sm">
                {t("list.coordinator", { name: o.coordinator.full_name })}
                <br />
                {t("list.counts", { requests: o.requests_count, deployed: o.deployed_count })}
              </p>
            </Card>
          ))}
        </CardGrid>
      )}
    </>
  );
}
