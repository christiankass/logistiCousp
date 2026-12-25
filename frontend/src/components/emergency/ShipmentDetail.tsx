"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { ApiError } from "@/lib/auth";
import { emergencyApi, type ShipmentDetail as Detail, type ShipmentStatus } from "@/lib/emergency";
import { toDate } from "@/lib/date";
import {
  Alerts,
  Button,
  Card,
  Fact,
  Facts,
  Field,
  FormGrid,
  Input,
  PageTitle,
  SectionTitle,
  Select,
  Table,
  Td,
  Textarea,
  TextLink,
  Th,
  Tr,
} from "../ui";
import { useSession } from "../useSession";
import { EmergencyNav, ShipmentBadge } from "./EmergencyNav";

const NEXT: Partial<Record<ShipmentStatus, ShipmentStatus[]>> = {
  PREPAREE: ["EN_TRANSIT", "PERDUE"],
  EN_TRANSIT: ["EN_TRANSIT", "LIVREE", "LIVREE_AVEC_ECART", "PERDUE"],
};

/** Fiche d'une expédition : chronologie des points de passage et réception. */
export function ShipmentDetail({ id }: { id: number }) {
  const t = useTranslations("Emergency");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    emergencyApi
      .shipment(ctx, id)
      .then(setDetail)
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, id, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  if (detail === null) {
    return (
      <>
        <EmergencyNav user={ctx.user} current={null} />
        {error ? <Alerts error={error} /> : <p className="text-muted">{t("loading")}</p>}
      </>
    );
  }
  const d = detail;
  const when = (v: string) => format.dateTime(toDate(v), "withTime");
  const qty = (v: number) => format.number(v, "quantity");

  return (
    <>
      <EmergencyNav user={ctx.user} current={null} />
      <p>
        <TextLink href="/shipments">← {t("shipment.back")}</TextLink>
      </p>
      <PageTitle>
        {d.number} <ShipmentBadge status={d.status} />
      </PageTitle>
      <Alerts notice={notice} />
      <Card as="div">
        <Facts>
          <Fact label={t("shipments.request")}>
            <TextLink href={`/requests/${d.request.id}`}>{d.request.number}</TextLink>
          </Fact>
          {d.operation && (
            <Fact label={t("shipment.operation")}>
              <TextLink href={`/emergencies/${d.operation.id}`}>{d.operation.code}</TextLink>
            </Fact>
          )}
          <Fact label={t("shipments.destination")}>{d.destination.name}</Fact>
          <Fact label={t("shipments.transport")}>
            {d.mission ? (
              <TextLink href={`/fleet/missions/${d.mission.id}`}>
                {d.mission.number}
                {d.mission.plate_number ? ` · ${d.mission.plate_number}` : ""}
              </TextLink>
            ) : (
              (d.carrier ?? "—")
            )}
          </Fact>
          {d.waybill_number && <Fact label={t("shipments.waybill")}>{d.waybill_number}</Fact>}
          <Fact label={t("shipments.dispatched")}>{d.dispatched_at ? when(d.dispatched_at) : "—"}</Fact>
          <Fact label={t("shipment.delivered")}>{d.delivered_at ? when(d.delivered_at) : "—"}</Fact>
          {d.received_by_name && <Fact label={t("shipment.receivedBy")}>{d.received_by_name}</Fact>}
        </Facts>
      </Card>

      <Card>
        <SectionTitle>{t("shipment.items")}</SectionTitle>
        <Table plain>
          <thead>
            <Tr>
              <Th>{t("needs.product")}</Th>
              <Th align="right">{t("needs.approved")}</Th>
              <Th align="right">{t("needs.shipped")}</Th>
            </Tr>
          </thead>
          <tbody>
            {d.items.map((i) => (
              <Tr key={i.code}>
                <Td>
                  {i.code} · {i.name}
                </Td>
                <Td align="right">{i.qty_approved === null ? "—" : `${qty(i.qty_approved)} ${i.unit_code}`}</Td>
                <Td align="right">
                  {qty(i.qty_shipped)} {i.unit_code}
                </Td>
              </Tr>
            ))}
          </tbody>
        </Table>
      </Card>

      <Card>
        <SectionTitle>{t("shipment.timeline")}</SectionTitle>
        <ol className="space-y-3 border-l-2 border-line pl-4">
          {d.events.map((ev) => (
            <li key={ev.id}>
              <ShipmentBadge status={ev.status} /> <strong>{ev.location ?? "—"}</strong>
              <span className="text-sm text-muted">
                {" "}
                · {when(ev.occurred_at)} · {ev.recorded_by}
                {ev.latitude !== null && ev.longitude !== null && ` · ${ev.latitude.toFixed(4)}, ${ev.longitude.toFixed(4)}`}
              </span>
              {ev.note && <div className="text-sm">{ev.note}</div>}
            </li>
          ))}
        </ol>
      </Card>

      {d.can.track && (
        <EventForm
          detail={d}
          onSaved={(saved, message) => {
            setDetail(saved);
            setNotice(message);
          }}
        />
      )}
    </>
  );
}

function EventForm({ detail, onSaved }: { detail: Detail; onSaved: (d: Detail, message: string) => void }) {
  const t = useTranslations("Emergency.shipment");
  const tc = useTranslations("Emergency");
  const ctx = useSession();
  const next = NEXT[detail.status] ?? [];
  const [status, setStatus] = useState<ShipmentStatus>(next[0] ?? "EN_TRANSIT");
  const [location, setLocation] = useState("");
  const [note, setNote] = useState("");
  const [receiver, setReceiver] = useState("");
  const [coords, setCoords] = useState<{ latitude: number; longitude: number } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  if (!ctx) return null;
  const session = ctx;
  const delivered = status === "LIVREE" || status === "LIVREE_AVEC_ECART";
  const noteRequired = status === "LIVREE_AVEC_ECART" || status === "PERDUE";

  const locate = () => {
    if (!("geolocation" in navigator)) return setError(t("noGeolocation"));
    navigator.geolocation.getCurrentPosition(
      (p) => setCoords({ latitude: p.coords.latitude, longitude: p.coords.longitude }),
      () => setError(t("noGeolocation")),
      { timeout: 10000 },
    );
  };

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setPending(true);
    setError(null);
    try {
      const saved = await emergencyApi.addEvent(session, detail.id, {
        status,
        location: location || undefined,
        note: note || undefined,
        received_by_name: delivered ? receiver : undefined,
        ...(coords ?? {}),
      });
      onSaved(saved, t("saved", { status: tc(`shipmentStatus.${status}`) }));
      setLocation("");
      setNote("");
      setCoords(null);
    } catch (err) {
      setError(err instanceof ApiError ? err.userMessage : tc("networkError"));
    } finally {
      setPending(false);
    }
  };

  return (
    <Card>
      <SectionTitle>{t("record")}</SectionTitle>
      <Alerts error={error} />
      <FormGrid onSubmit={submit}>
        <Field>
          {t("newStatus")}
          <Select value={status} onChange={(e) => setStatus(e.target.value as ShipmentStatus)}>
            {next.map((s) => (
              <option key={s} value={s}>
                {s === "EN_TRANSIT" && detail.status === "EN_TRANSIT" ? t("checkpoint") : tc(`shipmentStatus.${s}`)}
              </option>
            ))}
          </Select>
        </Field>
        <Field>
          {t("location")}
          <Input value={location} onChange={(e) => setLocation(e.target.value)} maxLength={150} placeholder={t("locationPlaceholder")} />
        </Field>
        <p className="text-sm">
          <Button type="button" variant="secondary" onClick={locate}>
            {t("locate")}
          </Button>{" "}
          {coords && <span className="text-muted">{t("located", { lat: coords.latitude.toFixed(4), lng: coords.longitude.toFixed(4) })}</span>}
        </p>
        {delivered && (
          <Field>
            {t("receivedBy")}
            <Input value={receiver} onChange={(e) => setReceiver(e.target.value)} required maxLength={150} />
          </Field>
        )}
        <Field>
          {noteRequired ? t("noteRequired") : t("note")}
          <Textarea value={note} onChange={(e) => setNote(e.target.value)} required={noteRequired} rows={2} />
        </Field>
        <Button type="submit" disabled={pending}>
          {pending ? tc("form.sending") : t("submit")}
        </Button>
      </FormGrid>
    </Card>
  );
}
