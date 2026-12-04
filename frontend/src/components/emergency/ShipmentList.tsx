"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { Link, useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { SHIPMENT_STATUSES, emergencyApi, type ShipmentSummary } from "@/lib/emergency";
import { Alerts, toDate } from "../common/ui";
import { useSession } from "../useSession";
import { EmergencyNav, ShipmentBadge } from "./EmergencyNav";

type Candidates = Awaited<ReturnType<typeof emergencyApi.candidates>>;

/** Expéditions (RG-51) : suivi jusqu'à la réception, création depuis une demande approuvée. */
export function ShipmentList() {
  const t = useTranslations("Emergency");
  const format = useFormatter();
  const ctx = useSession();
  const [status, setStatus] = useState("");
  const [rows, setRows] = useState<ShipmentSummary[] | null>(null);
  const [canCreate, setCanCreate] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    emergencyApi
      .shipments(ctx, { status: status || undefined })
      .then((r) => {
        setRows(r.data);
        setCanCreate(r.can.create);
      })
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, status, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;

  return (
    <>
      <EmergencyNav user={ctx.user} current="shipments" />
      <h1>{t("shipments.title")}</h1>
      <p className="muted">{t("shipments.intro")}</p>
      <div className="filters">
        <label>
          {t("list.statusFilter")}
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("list.allStatuses")}</option>
            {SHIPMENT_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`shipmentStatus.${s}`)}
              </option>
            ))}
          </select>
        </label>
      </div>
      <Alerts error={error} />
      {canCreate && <NewShipment />}
      {rows === null ? (
        <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("shipments.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("shipments.number")}</th>
                <th>{t("shipments.status")}</th>
                <th>{t("shipments.request")}</th>
                <th>{t("shipments.destination")}</th>
                <th>{t("shipments.transport")}</th>
                <th>{t("shipments.lastLocation")}</th>
                <th>{t("shipments.dispatched")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((s) => (
                <tr key={s.id}>
                  <td>
                    <Link href={`/shipments/${s.id}`}>{s.number}</Link>
                    {s.operation && <div className="small muted">{s.operation.code}</div>}
                  </td>
                  <td>
                    <ShipmentBadge status={s.status} />
                  </td>
                  <td>
                    <Link href={`/requests/${s.request.id}`}>{s.request.number}</Link>
                  </td>
                  <td>{s.destination.name}</td>
                  <td>{s.mission ? `${s.mission.number}${s.mission.plate_number ? ` · ${s.mission.plate_number}` : ""}` : (s.carrier ?? "—")}</td>
                  <td>{s.last_location ?? "—"}</td>
                  <td>{s.dispatched_at ? format.dateTime(toDate(s.dispatched_at), "withTime") : "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}

function NewShipment() {
  const t = useTranslations("Emergency.shipments");
  const tc = useTranslations("Emergency");
  const ctx = useSession();
  const router = useRouter();
  const [candidates, setCandidates] = useState<Candidates | null>(null);
  const [requestId, setRequestId] = useState("");
  const [missionId, setMissionId] = useState("");
  const [carrier, setCarrier] = useState("");
  const [waybill, setWaybill] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    emergencyApi.candidates(ctx).then(setCandidates).catch(() => setCandidates({ requests: [], missions: [] }));
  }, [ctx]);

  if (!ctx || candidates === null) return null;
  const session = ctx;

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setPending(true);
    setError(null);
    try {
      const created = await emergencyApi.createShipment(session, {
        request_id: Number(requestId),
        mission_id: missionId ? Number(missionId) : null,
        carrier: carrier || undefined,
        waybill_number: waybill || undefined,
      });
      router.push(`/shipments/${created.id}`);
    } catch (err) {
      setError(err instanceof ApiError ? err.userMessage : tc("networkError"));
      setPending(false);
    }
  };

  return (
    <details className="card">
      <summary>{t("create")}</summary>
      {candidates.requests.length === 0 ? (
        <p className="muted">{t("noCandidates")}</p>
      ) : (
        <form onSubmit={submit} className="form-grid">
          <Alerts error={error} />
          <label>
            {t("request")}
            <select required value={requestId} onChange={(e) => setRequestId(e.target.value)}>
              <option value="">{t("choose")}</option>
              {candidates.requests.map((r) => (
                <option key={r.id} value={r.id}>
                  {r.number} · {r.destination}
                  {r.operation_code ? ` · ${r.operation_code}` : ""}
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("mission")}
            <select value={missionId} onChange={(e) => setMissionId(e.target.value)}>
              <option value="">{t("noMission")}</option>
              {candidates.missions.map((m) => (
                <option key={m.id} value={m.id}>
                  {m.number} · {m.destination}
                  {m.plate_number ? ` · ${m.plate_number}` : ""}
                </option>
              ))}
            </select>
          </label>
          {!missionId && (
            <label>
              {t("carrier")}
              <input value={carrier} onChange={(e) => setCarrier(e.target.value)} required maxLength={150} />
            </label>
          )}
          <label>
            {t("waybill")}
            <input value={waybill} onChange={(e) => setWaybill(e.target.value)} maxLength={50} />
          </label>
          <p className="small muted">{t("createHint")}</p>
          <button type="submit" disabled={pending}>
            {pending ? tc("form.sending") : t("submit")}
          </button>
        </form>
      )}
    </details>
  );
}
