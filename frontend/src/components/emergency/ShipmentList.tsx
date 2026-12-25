"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { SHIPMENT_STATUSES, emergencyApi, type ShipmentSummary } from "@/lib/emergency";
import { toDate } from "@/lib/date";
import { Alerts, Button, Disclosure, Field, FilterBar, FormGrid, Input, PageTitle, Select, Table, Td, TextLink, Th, Tr } from "../ui";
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

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;

  return (
    <>
      <EmergencyNav user={ctx.user} current="shipments" />
      <PageTitle>{t("shipments.title")}</PageTitle>
      <p className="text-muted">{t("shipments.intro")}</p>
      <FilterBar>
        <Field>
          {t("list.statusFilter")}
          <Select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("list.allStatuses")}</option>
            {SHIPMENT_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`shipmentStatus.${s}`)}
              </option>
            ))}
          </Select>
        </Field>
      </FilterBar>
      <Alerts error={error} />
      {canCreate && <NewShipment />}
      {rows === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("shipments.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("shipments.number")}</Th>
              <Th>{t("shipments.status")}</Th>
              <Th>{t("shipments.request")}</Th>
              <Th>{t("shipments.destination")}</Th>
              <Th>{t("shipments.transport")}</Th>
              <Th>{t("shipments.lastLocation")}</Th>
              <Th>{t("shipments.dispatched")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((s) => (
              <Tr key={s.id}>
                <Td>
                  <TextLink href={`/shipments/${s.id}`}>{s.number}</TextLink>
                  {s.operation && <div className="text-xs text-muted">{s.operation.code}</div>}
                </Td>
                <Td>
                  <ShipmentBadge status={s.status} />
                </Td>
                <Td>
                  <TextLink href={`/requests/${s.request.id}`}>{s.request.number}</TextLink>
                </Td>
                <Td>{s.destination.name}</Td>
                <Td>{s.mission ? `${s.mission.number}${s.mission.plate_number ? ` · ${s.mission.plate_number}` : ""}` : (s.carrier ?? "—")}</Td>
                <Td>{s.last_location ?? "—"}</Td>
                <Td>{s.dispatched_at ? format.dateTime(toDate(s.dispatched_at), "withTime") : "—"}</Td>
              </Tr>
            ))}
          </tbody>
        </Table>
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
    <Disclosure title={t("create")}>
      {candidates.requests.length === 0 ? (
        <p className="text-muted">{t("noCandidates")}</p>
      ) : (
        <FormGrid onSubmit={submit}>
          <Alerts error={error} />
          <Field>
            {t("request")}
            <Select required value={requestId} onChange={(e) => setRequestId(e.target.value)}>
              <option value="">{t("choose")}</option>
              {candidates.requests.map((r) => (
                <option key={r.id} value={r.id}>
                  {r.number} · {r.destination}
                  {r.operation_code ? ` · ${r.operation_code}` : ""}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("mission")}
            <Select value={missionId} onChange={(e) => setMissionId(e.target.value)}>
              <option value="">{t("noMission")}</option>
              {candidates.missions.map((m) => (
                <option key={m.id} value={m.id}>
                  {m.number} · {m.destination}
                  {m.plate_number ? ` · ${m.plate_number}` : ""}
                </option>
              ))}
            </Select>
          </Field>
          {!missionId && (
            <Field>
              {t("carrier")}
              <Input value={carrier} onChange={(e) => setCarrier(e.target.value)} required maxLength={150} />
            </Field>
          )}
          <Field>
            {t("waybill")}
            <Input value={waybill} onChange={(e) => setWaybill(e.target.value)} maxLength={50} />
          </Field>
          <p className="text-sm text-muted">{t("createHint")}</p>
          <Button type="submit" disabled={pending}>
            {pending ? tc("form.sending") : t("submit")}
          </Button>
        </FormGrid>
      )}
    </Disclosure>
  );
}
