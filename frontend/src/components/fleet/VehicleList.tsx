"use client";

import { useTranslations } from "next-intl";
import { useCallback, useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { fleetApi, type FleetOptions, type Vehicle } from "@/lib/fleet";
import { Alerts } from "../common/ui";
import { useSession } from "../useSession";
import { FleetNav, VehicleBadge } from "./FleetNav";

const blank = { plate_number: "", home_site_id: "", brand: "", model: "", vehicle_type: "4X4", fuel_type: "DIESEL", tank_capacity_l: "", current_odometer_km: "" };

/** Véhicules de vos sites et état de leurs documents (RG-44). */
export function VehicleList() {
  const t = useTranslations("Fleet");
  const ctx = useSession();
  const [q, setQ] = useState("");
  const [rows, setRows] = useState<Vehicle[] | null>(null);
  const [canManage, setCanManage] = useState(false);
  const [options, setOptions] = useState<FleetOptions | null>(null);
  const [form, setForm] = useState<typeof blank | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const load = useCallback(() => {
    if (!ctx) return;
    fleetApi
      .vehicles(ctx, { q: q.trim() })
      .then((r) => {
        setRows(r.data);
        setCanManage(r.can.manage);
      })
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, q, t]);

  useEffect(() => {
    const timer = setTimeout(load, q ? 300 : 0);
    return () => clearTimeout(timer);
  }, [load, q]);
  useEffect(() => {
    if (ctx) fleetApi.options(ctx).then(setOptions).catch(() => undefined);
  }, [ctx]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;
  const sites = options?.sites.filter((s) => s.manage) ?? [];

  async function save() {
    if (!form) return;
    setError(null);
    try {
      const saved = await fleetApi.createVehicle(session, {
        plate_number: form.plate_number, home_site_id: Number(form.home_site_id || sites[0]?.id), brand: form.brand || null, model: form.model || null,
        vehicle_type: form.vehicle_type, fuel_type: form.fuel_type, tank_capacity_l: form.tank_capacity_l ? Number(form.tank_capacity_l) : null,
        current_odometer_km: form.current_odometer_km ? Number(form.current_odometer_km) : 0,
      });
      setNotice(t("vehicles.saved", { plate: saved.plate_number }));
      setForm(null);
      load();
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    }
  }
  const set = (key: keyof typeof blank) => (e: { target: { value: string } }) => setForm((f) => (f ? { ...f, [key]: e.target.value } : f));

  return (
    <>
      <FleetNav user={session.user} current="vehicles" />
      <h1>{t("vehicles.title")}</h1>
      <p className="muted">{t("vehicles.intro")}</p>
      <div className="filters">
        <label>
          {t("list.search")}
          <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("vehicles.searchPlaceholder")} />
        </label>
        {canManage && !form && (
          <button type="button" onClick={() => setForm({ ...blank })}>
            {t("vehicles.new")}
          </button>
        )}
      </div>
      <Alerts notice={notice} error={error} />
      {form && (
        <form
          className="card form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          <h2 className="wide">{t("vehicles.new")}</h2>
          <label>
            {t("vehicles.plate")}
            <input required minLength={3} value={form.plate_number} onChange={set("plate_number")} />
          </label>
          <label>
            {t("vehicles.site")}
            <select value={form.home_site_id || String(sites[0]?.id ?? "")} onChange={set("home_site_id")}>
              {sites.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.code} – {s.name}
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("vehicles.type")}
            <select value={form.vehicle_type} onChange={set("vehicle_type")}>
              {(options?.vehicle_types ?? []).map((v) => (
                <option key={v} value={v}>
                  {t(`vehicleType.${v}`)}
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("vehicles.fuelType")}
            <select value={form.fuel_type} onChange={set("fuel_type")}>
              {(options?.fuel_types ?? []).map((v) => (
                <option key={v} value={v}>
                  {t(`fuelType.${v}`)}
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("vehicles.brand")}
            <input value={form.brand} onChange={set("brand")} />
          </label>
          <label>
            {t("vehicles.model")}
            <input value={form.model} onChange={set("model")} />
          </label>
          <label>
            {t("vehicles.tank")}
            <input type="number" min={1} value={form.tank_capacity_l} onChange={set("tank_capacity_l")} />
          </label>
          <label>
            {t("vehicles.odometer")}
            <input type="number" min={0} value={form.current_odometer_km} onChange={set("current_odometer_km")} />
          </label>
          <div className="actions wide">
            <button type="submit">{t("vehicles.save")}</button>
            <button type="button" className="secondary" onClick={() => setForm(null)}>
              {t("vehicles.cancel")}
            </button>
          </div>
        </form>
      )}
      {rows === null ? (
        <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("vehicles.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("vehicles.plate")}</th>
                <th>{t("vehicles.type")}</th>
                <th className="num">{t("vehicles.odometer")}</th>
                <th>{t("vehicles.documents")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((v) => (
                <tr key={v.id}>
                  <td>
                    <Link href={`/fleet/vehicles/${v.id}`}>
                      <strong>{v.plate_number}</strong>
                    </Link>
                    <div>
                      <VehicleBadge status={v.status} />
                    </div>
                  </td>
                  <td>
                    {[v.brand, v.model].filter(Boolean).join(" ")}
                    <div className="muted small">
                      {t(`vehicleType.${v.vehicle_type}`)} · {v.site.code}
                    </div>
                  </td>
                  <td className="num">{v.current_odometer_km.toLocaleString(session.locale)} km</td>
                  <td>
                    {v.missing_documents.length === 0 ? (
                      <span className="badge ok">{t("vehicles.ok")}</span>
                    ) : (
                      <span className="badge danger">{t("vehicles.missing", { list: v.missing_documents.map((d) => t(`documentType.${d}`)).join(", ") })}</span>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}
