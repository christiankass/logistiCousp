"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { MISSION_STATUSES, fleetApi, type MissionSummary, type MissionView } from "@/lib/fleet";
import { Alerts, Button, Field, FilterBar, Input, PageTitle, Select, Table, Td, TextLink, Th, Tr } from "../ui";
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

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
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
      <PageTitle>{t(`views.${view}`)}</PageTitle>
      <p className="text-muted">{t(`viewIntro.${view}`)}</p>
      <FilterBar>
        <Field>
          {t("list.search")}
          <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("list.searchPlaceholder")} />
        </Field>
        <Field>
          {t("list.statusFilter")}
          <Select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("list.allStatuses")}</option>
            {MISSION_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`missionStatus.${s}`)}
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
        <Table>
          <thead>
            <Tr>
              <Th>{t("list.number")}</Th>
              <Th>{t("list.destination")}</Th>
              <Th>{t("list.period")}</Th>
              <Th>{t("list.vehicle")}</Th>
              <Th>{t("list.requestedBy")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <Tr key={r.id}>
                <Td>
                  <TextLink href={`/fleet/missions/${r.id}`}>
                    <strong>{r.number}</strong>
                  </TextLink>
                  <div>
                    <MissionBadge status={r.status} />
                  </div>
                </Td>
                <Td>
                  {r.destination}
                  <div className="text-xs text-muted">{r.purpose}</div>
                </Td>
                <Td>{range(r.planned_start, r.planned_end)}</Td>
                <Td>
                  {r.vehicle ? r.vehicle.plate_number : <span className="text-muted">{t("list.notAssigned")}</span>}
                  {r.driver && <div className="text-xs text-muted">{r.driver.full_name}</div>}
                </Td>
                <Td>{r.requested_by.full_name}</Td>
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
      {cursor && (
        <p>
          <Button type="button" variant="secondary" onClick={loadMore}>
            {t("list.loadMore")}
          </Button>
        </p>
      )}
    </>
  );
}
