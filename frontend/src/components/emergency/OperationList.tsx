"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { OPERATION_STATUSES, emergencyApi, type OperationSummary } from "@/lib/emergency";
import { Alerts } from "../common/ui";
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

  if (!ctx) return <p className="muted">{t("loading")}</p>;

  return (
    <>
      <EmergencyNav user={ctx.user} current="operations" />
      <h1>{t("list.title")}</h1>
      <p className="muted">{t("list.intro")}</p>
      <div className="filters">
        <label>
          {t("list.statusFilter")}
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="OPEN">{t("list.open")}</option>
            <option value="">{t("list.allStatuses")}</option>
            {OPERATION_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`status.${s}`)}
              </option>
            ))}
          </select>
        </label>
      </div>
      <Alerts error={error} />
      {rows === null ? (
        <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("list.empty")}</p>
      ) : (
        <div className="grid">
          {rows.map((o) => (
            <section key={o.id} className="card">
              <h2>
                <Link href={`/emergencies/${o.id}`}>{o.code}</Link> <OperationBadge status={o.status} />
              </h2>
              <p>
                <strong>{o.name}</strong>
              </p>
              <p className="muted small">
                {t(`hazard.${o.hazard}`)} · {o.province.name} · {t("list.since", { date: format.dateTime(new Date(o.started_at), "short") })}
              </p>
              <p className="small">
                {t("list.coordinator", { name: o.coordinator.full_name })}
                <br />
                {t("list.counts", { requests: o.requests_count, deployed: o.deployed_count })}
              </p>
            </section>
          ))}
        </div>
      )}
    </>
  );
}
