"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { MISSION_STATUSES, fleetApi, type MissionSummary, type MissionView } from "@/lib/fleet";
import { Alerts } from "../common/ui";
import { useSession } from "../useSession";
import { FleetNav, MissionBadge } from "./FleetNav";

/** Missions : toutes, à planifier, mes demandes, mes trajets. */
export function MissionList({ view }: { view: MissionView }) {
  const t = useTranslations("Fleet");
  const format = useFormatter();
  const ctx = useSession();
  const [status, setStatus] = useState("");
  const [q, setQ] = useState("");
  const [rows, setRows] = useState<MissionSummary[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    const timer = setTimeout(() => {
      fleetApi
        .missions(ctx, { view, status, q: q.trim() })
        .then((r) => {
          setRows(r.data);
          setCursor(r.next_cursor);
        })
        .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }, q ? 300 : 0);
    return () => clearTimeout(timer);
  }, [ctx, view, status, q, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  async function loadMore() {
    if (!cursor) return;
    const r = await fleetApi.missions(session, { view, status, q: q.trim(), cursor });
    setRows((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  const range = (a: string, b: string) => format.dateTimeRange(new Date(a), new Date(b), "withTime");

  return (
    <>
      <FleetNav user={session.user} current={view} />
      <h1>{t(`views.${view}`)}</h1>
      <p className="muted">{t(`viewIntro.${view}`)}</p>
      <div className="filters">
        <label>
          {t("list.search")}
          <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("list.searchPlaceholder")} />
        </label>
        <label>
          {t("list.statusFilter")}
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("list.allStatuses")}</option>
            {MISSION_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`missionStatus.${s}`)}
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
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("list.number")}</th>
                <th>{t("list.destination")}</th>
                <th>{t("list.period")}</th>
                <th>{t("list.vehicle")}</th>
                <th>{t("list.requestedBy")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id}>
                  <td>
                    <Link href={`/fleet/missions/${r.id}`}>
                      <strong>{r.number}</strong>
                    </Link>
                    <div>
                      <MissionBadge status={r.status} />
                    </div>
                  </td>
                  <td>
                    {r.destination}
                    <div className="muted small">{r.purpose}</div>
                  </td>
                  <td>{range(r.planned_start, r.planned_end)}</td>
                  <td>
                    {r.vehicle ? r.vehicle.plate_number : <span className="muted">{t("list.notAssigned")}</span>}
                    {r.driver && <div className="muted small">{r.driver.full_name}</div>}
                  </td>
                  <td>{r.requested_by.full_name}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {cursor && (
        <p>
          <button type="button" className="secondary" onClick={loadMore}>
            {t("list.loadMore")}
          </button>
        </p>
      )}
    </>
  );
}
