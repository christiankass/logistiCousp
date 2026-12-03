"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useCallback, useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { fleetApi, type DocumentType, type VehicleDetail as Detail } from "@/lib/fleet";
import { parseNumber } from "@/lib/procurement";
import { Alerts, Fact, toDate } from "../common/ui";
import { useSession } from "../useSession";
import { FleetNav, MissionBadge, VehicleBadge } from "./FleetNav";

const DOC_TYPES: DocumentType[] = ["ASSURANCE", "CONTROLE_TECHNIQUE", "VIGNETTE", "CARTE_ROSE", "AUTORISATION"];

/** Fiche véhicule : documents de bord (RG-44), carburant et consommation (RG-43), missions. */
export function VehicleDetail({ id }: { id: number }) {
  const t = useTranslations("Fleet");
  const format = useFormatter();
  const ctx = useSession();
  const [d, setDetail] = useState<Detail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [doc, setDoc] = useState({ doc_type: "ASSURANCE" as DocumentType, reference: "", valid_from: "", valid_to: "" });
  const [fuel, setFuel] = useState({ liters: "", odometer_km: "", unit_price: "", station: "", is_full_tank: true });

  const load = useCallback(() => {
    if (!ctx) return;
    fleetApi.vehicle(ctx, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, id, t]);
  useEffect(load, [load]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;
  if (d === null) {
    return (
      <>
        <FleetNav user={session.user} current="vehicles" />
        {error ? <Alerts error={error} /> : <p className="muted">{t("loading")}</p>}
      </>
    );
  }
  const date = (v: string) => format.dateTime(toDate(v), "short");
  const today = new Date().toISOString().slice(0, 10);

  async function act(action: () => Promise<unknown>, message: () => string) {
    setError(null);
    setNotice(null);
    try {
      await action();
      setNotice(message());
      load();
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    }
  }

  return (
    <>
      <FleetNav user={session.user} current="vehicles" />
      <p>
        <Link href="/fleet/vehicles">← {t("vehicle.back")}</Link>
      </p>
      <h1>
        {d.plate_number} <VehicleBadge status={d.status} />
      </h1>
      <p className="muted">
        {[d.brand, d.model].filter(Boolean).join(" ")} · {t(`vehicleType.${d.vehicle_type}`)} ·{" "}
        {d.available_for_missions ? t("vehicles.available") : t("vehicles.unavailable")}
      </p>
      {d.status !== "REFORME" && session.user.modules.some((m) => m.code === "MNT") && (
        <p>
          <Link href={`/maintenance/new?vehicle=${d.id}`} className="button-link secondary">
            {t("vehicle.reportBreakdown")}
          </Link>
        </p>
      )}
      <Alerts notice={notice} error={error} />
      <div className="grid">
        <section className="card">
          <h2>{t("vehicle.facts")}</h2>
          <dl className="facts">
            <Fact label={t("vehicles.site")}>{d.site.code} – {d.site.name}</Fact>
            <Fact label={t("vehicles.odometer")}>{format.number(d.current_odometer_km)} km</Fact>
            <Fact label={t("vehicles.fuelType")}>{t(`fuelType.${d.fuel_type}`)}</Fact>
            {d.tank_capacity_l !== null && <Fact label={t("vehicles.tank")}>{format.number(d.tank_capacity_l)} L</Fact>}
            {d.chassis_number && <Fact label={t("vehicles.chassis")}>{d.chassis_number}</Fact>}
          </dl>
          {d.can.edit && (d.status === "DISPONIBLE" || d.status === "IMMOBILISE") && (
            <p>
              <button
                type="button"
                className="secondary"
                onClick={() => act(() => fleetApi.updateVehicle(session, d.id, { status: d.status === "DISPONIBLE" ? "IMMOBILISE" : "DISPONIBLE" }), () => t("vehicle.statusSaved"))}
              >
                {d.status === "DISPONIBLE" ? t("vehicle.immobilize") : t("vehicle.release")}
              </button>
            </p>
          )}
        </section>
        <section className="card">
          <h2>{t("vehicle.documentsTitle")}</h2>
          {d.documents.length === 0 ? (
            <p className="muted">{t("vehicle.noDocument")}</p>
          ) : (
            <ul className="history">
              {d.documents.map((x) => (
                <li key={x.id}>
                  <strong>{t(`documentType.${x.doc_type}`)}</strong> {x.reference && `· ${x.reference}`}
                  <div className="small">
                    {t("vehicle.validity", { from: date(x.valid_from), to: date(x.valid_to) })}
                    {x.valid_to < today && <span className="badge danger">{t("vehicle.expired")}</span>}
                  </div>
                </li>
              ))}
            </ul>
          )}
          {d.can.edit && (
            <form
              className="form-grid"
              onSubmit={(e) => {
                e.preventDefault();
                void act(() => fleetApi.addDocument(session, d.id, { ...doc, reference: doc.reference || undefined }), () => t("vehicle.documentSaved"));
              }}
            >
              <h3 className="wide">{t("vehicle.addDocument")}</h3>
              <label>
                {t("vehicle.docType")}
                <select value={doc.doc_type} onChange={(e) => setDoc({ ...doc, doc_type: e.target.value as DocumentType })}>
                  {DOC_TYPES.map((x) => (
                    <option key={x} value={x}>
                      {t(`documentType.${x}`)}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                {t("vehicle.reference")}
                <input value={doc.reference} onChange={(e) => setDoc({ ...doc, reference: e.target.value })} />
              </label>
              <label>
                {t("vehicle.from")}
                <input type="date" required value={doc.valid_from} onChange={(e) => setDoc({ ...doc, valid_from: e.target.value })} />
              </label>
              <label>
                {t("vehicle.to")}
                <input type="date" required value={doc.valid_to} onChange={(e) => setDoc({ ...doc, valid_to: e.target.value })} />
              </label>
              <div className="actions wide">
                <button type="submit" className="secondary">
                  {t("vehicle.add")}
                </button>
              </div>
            </form>
          )}
        </section>
      </div>

      <h2>{t("vehicle.fuelTitle")}</h2>
      <p className="muted">
        {d.average_l_per_100km === null ? t("vehicle.noAverage") : t("vehicle.average", { value: format.number(d.average_l_per_100km) })}
      </p>
      {d.can.record_fuel && (
        <form
          className="card form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void (async () => {
              setError(null);
              setNotice(null);
              try {
                const r = await fleetApi.recordFuel(session, {
                  vehicle_id: d.id, liters: parseNumber(fuel.liters), odometer_km: Number(fuel.odometer_km),
                  unit_price: fuel.unit_price ? parseNumber(fuel.unit_price) : null, station: fuel.station || undefined, is_full_tank: fuel.is_full_tank,
                });
                setNotice(r.anomaly
                  ? t("vehicle.fuelAnomaly", { consumption: format.number(r.anomaly.consumption), average: format.number(r.anomaly.average) })
                  : t("vehicle.fuelSaved"));
                setFuel({ liters: "", odometer_km: "", unit_price: "", station: "", is_full_tank: true });
                load();
              } catch (err) {
                setError(err instanceof ApiError ? err.userMessage : t("networkError"));
              }
            })();
          }}
        >
          <h3 className="wide">{t("vehicle.recordFuel")}</h3>
          <label>
            {t("vehicle.liters")}
            <input required value={fuel.liters} onChange={(e) => setFuel({ ...fuel, liters: e.target.value })} />
          </label>
          <label>
            {t("vehicle.odometer")}
            <input type="number" min={0} required value={fuel.odometer_km} onChange={(e) => setFuel({ ...fuel, odometer_km: e.target.value })} />
          </label>
          <label>
            {t("vehicle.unitPrice")}
            <input value={fuel.unit_price} onChange={(e) => setFuel({ ...fuel, unit_price: e.target.value })} />
          </label>
          <label>
            {t("vehicle.station")}
            <input value={fuel.station} onChange={(e) => setFuel({ ...fuel, station: e.target.value })} />
          </label>
          <label className="checkbox">
            <input type="checkbox" checked={fuel.is_full_tank} onChange={(e) => setFuel({ ...fuel, is_full_tank: e.target.checked })} />
            {t("vehicle.fullTank")}
          </label>
          <div className="actions wide">
            <button type="submit">{t("vehicle.confirmFuel")}</button>
          </div>
        </form>
      )}
      {d.fuel_records.length === 0 ? (
        <p className="muted">{t("vehicle.noFuel")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("vehicle.odometer")}</th>
                <th className="num">{t("vehicle.liters")}</th>
                <th className="num">{t("vehicle.consumption")}</th>
                <th>{t("vehicle.station")}</th>
              </tr>
            </thead>
            <tbody>
              {d.fuel_records.map((f) => (
                <tr key={f.id}>
                  <td>
                    {format.number(f.odometer_km)} km
                    <div className="muted small">{format.dateTime(new Date(f.occurred_at), "short")}</div>
                  </td>
                  <td className="num">{format.number(f.liters)}</td>
                  <td className="num">
                    {f.l_per_100km === null ? "—" : format.number(f.l_per_100km)}
                    {f.anomaly && (
                      <div>
                        <span className="badge danger" title={t("vehicle.anomaly")}>
                          {t("vehicle.anomaly")}
                        </span>
                      </div>
                    )}
                  </td>
                  <td>{f.station ?? "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      <h2>{t("vehicle.missions")}</h2>
      {d.missions.length === 0 ? (
        <p className="muted">{t("vehicle.noMission")}</p>
      ) : (
        <ul className="history">
          {d.missions.map((m) => (
            <li key={m.id}>
              <Link href={`/fleet/missions/${m.id}`}>{m.number}</Link> <MissionBadge status={m.status} /> · {m.destination}
              {m.driver && ` · ${m.driver}`}
              {m.distance_km !== null && ` · ${format.number(m.distance_km)} km`}
            </li>
          ))}
        </ul>
      )}
    </>
  );
}
