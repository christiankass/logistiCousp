"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { emergencyApi, type ShipmentDetail as Detail, type ShipmentStatus } from "@/lib/emergency";
import { Alerts, Fact, toDate } from "../common/ui";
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

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  if (detail === null) {
    return (
      <>
        <EmergencyNav user={ctx.user} current={null} />
        {error ? <Alerts error={error} /> : <p className="muted">{t("loading")}</p>}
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
        <Link href="/shipments">← {t("shipment.back")}</Link>
      </p>
      <h1>
        {d.number} <ShipmentBadge status={d.status} />
      </h1>
      <Alerts notice={notice} />
      <div className="card">
        <dl className="facts">
          <Fact label={t("shipments.request")}>
            <Link href={`/requests/${d.request.id}`}>{d.request.number}</Link>
          </Fact>
          {d.operation && (
            <Fact label={t("shipment.operation")}>
              <Link href={`/emergencies/${d.operation.id}`}>{d.operation.code}</Link>
            </Fact>
          )}
          <Fact label={t("shipments.destination")}>{d.destination.name}</Fact>
          <Fact label={t("shipments.transport")}>
            {d.mission ? (
              <Link href={`/fleet/missions/${d.mission.id}`}>
                {d.mission.number}
                {d.mission.plate_number ? ` · ${d.mission.plate_number}` : ""}
              </Link>
            ) : (
              (d.carrier ?? "—")
            )}
          </Fact>
          {d.waybill_number && <Fact label={t("shipments.waybill")}>{d.waybill_number}</Fact>}
          <Fact label={t("shipments.dispatched")}>{d.dispatched_at ? when(d.dispatched_at) : "—"}</Fact>
          <Fact label={t("shipment.delivered")}>{d.delivered_at ? when(d.delivered_at) : "—"}</Fact>
          {d.received_by_name && <Fact label={t("shipment.receivedBy")}>{d.received_by_name}</Fact>}
        </dl>
      </div>

      <section className="card">
        <h2>{t("shipment.items")}</h2>
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("needs.product")}</th>
                <th className="num">{t("needs.approved")}</th>
                <th className="num">{t("needs.shipped")}</th>
              </tr>
            </thead>
            <tbody>
              {d.items.map((i) => (
                <tr key={i.code}>
                  <td>
                    {i.code} · {i.name}
                  </td>
                  <td className="num">{i.qty_approved === null ? "—" : `${qty(i.qty_approved)} ${i.unit_code}`}</td>
                  <td className="num">
                    {qty(i.qty_shipped)} {i.unit_code}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      <section className="card">
        <h2>{t("shipment.timeline")}</h2>
        <ol className="timeline">
          {d.events.map((ev) => (
            <li key={ev.id}>
              <ShipmentBadge status={ev.status} /> <strong>{ev.location ?? "—"}</strong>
              <span className="muted small">
                {" "}
                · {when(ev.occurred_at)} · {ev.recorded_by}
                {ev.latitude !== null && ev.longitude !== null && ` · ${ev.latitude.toFixed(4)}, ${ev.longitude.toFixed(4)}`}
              </span>
              {ev.note && <div className="small">{ev.note}</div>}
            </li>
          ))}
        </ol>
      </section>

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
    <section className="card">
      <h2>{t("record")}</h2>
      <Alerts error={error} />
      <form onSubmit={submit} className="form-grid">
        <label>
          {t("newStatus")}
          <select value={status} onChange={(e) => setStatus(e.target.value as ShipmentStatus)}>
            {next.map((s) => (
              <option key={s} value={s}>
                {s === "EN_TRANSIT" && detail.status === "EN_TRANSIT" ? t("checkpoint") : tc(`shipmentStatus.${s}`)}
              </option>
            ))}
          </select>
        </label>
        <label>
          {t("location")}
          <input value={location} onChange={(e) => setLocation(e.target.value)} maxLength={150} placeholder={t("locationPlaceholder")} />
        </label>
        <p className="small">
          <button type="button" className="secondary" onClick={locate}>
            {t("locate")}
          </button>{" "}
          {coords && <span className="muted">{t("located", { lat: coords.latitude.toFixed(4), lng: coords.longitude.toFixed(4) })}</span>}
        </p>
        {delivered && (
          <label>
            {t("receivedBy")}
            <input value={receiver} onChange={(e) => setReceiver(e.target.value)} required maxLength={150} />
          </label>
        )}
        <label>
          {noteRequired ? t("noteRequired") : t("note")}
          <textarea value={note} onChange={(e) => setNote(e.target.value)} required={noteRequired} rows={2} />
        </label>
        <button type="submit" disabled={pending}>
          {pending ? tc("form.sending") : t("submit")}
        </button>
      </form>
    </section>
  );
}
