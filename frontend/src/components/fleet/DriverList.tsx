"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useCallback, useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { fleetApi, type Driver, type FleetOptions } from "@/lib/fleet";
import { Alerts, toDate } from "../common/ui";
import { useSession } from "../useSession";
import { FleetNav } from "./FleetNav";

type Form = { id: number | null; organization_id: string; full_name: string; license_number: string; license_categories: string; license_valid_to: string; user_id: string; is_active: boolean };

/** Chauffeurs : permis, validité, compte SIGLS rattaché. */
export function DriverList() {
  const t = useTranslations("Fleet");
  const format = useFormatter();
  const ctx = useSession();
  const [rows, setRows] = useState<Driver[] | null>(null);
  const [canManage, setCanManage] = useState(false);
  const [options, setOptions] = useState<FleetOptions | null>(null);
  const [form, setForm] = useState<Form | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const load = useCallback(() => {
    if (!ctx) return;
    fleetApi
      .drivers(ctx)
      .then((r) => {
        setRows(r.data);
        setCanManage(r.can.manage);
      })
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, t]);
  useEffect(load, [load]);
  useEffect(() => {
    if (ctx) fleetApi.options(ctx).then(setOptions).catch(() => undefined);
  }, [ctx]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;
  const orgs = options?.organizations ?? [];

  async function save() {
    if (!form) return;
    setError(null);
    const body = {
      full_name: form.full_name, license_number: form.license_number, license_categories: form.license_categories,
      license_valid_to: form.license_valid_to, user_id: form.user_id ? Number(form.user_id) : null, is_active: form.is_active,
    };
    try {
      if (form.id === null) {
        await fleetApi.createDriver(session, { ...body, organization_id: Number(form.organization_id || orgs[0]?.id) });
      } else {
        await fleetApi.updateDriver(session, form.id, body);
      }
      setNotice(t("drivers.saved"));
      setForm(null);
      load();
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    }
  }
  const set = (key: keyof Form) => (e: { target: { value: string } }) => setForm((f) => (f ? { ...f, [key]: e.target.value } : f));

  return (
    <>
      <FleetNav user={session.user} current="drivers" />
      <h1>{t("drivers.title")}</h1>
      <p className="muted">{t("drivers.intro")}</p>
      {canManage && !form && (
        <p>
          <button type="button" onClick={() => setForm({ id: null, organization_id: "", full_name: "", license_number: "", license_categories: "B", license_valid_to: "", user_id: "", is_active: true })}>
            {t("drivers.new")}
          </button>
        </p>
      )}
      <Alerts notice={notice} error={error} />
      {form && (
        <form
          className="card form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          <h2 className="wide">{form.id === null ? t("drivers.new") : t("drivers.edit")}</h2>
          {form.id === null && orgs.length > 1 && (
            <label>
              {t("drivers.organization")}
              <select value={form.organization_id} onChange={set("organization_id")}>
                {orgs.map((o) => (
                  <option key={o.id} value={o.id}>
                    {o.code}
                  </option>
                ))}
              </select>
            </label>
          )}
          <label>
            {t("drivers.name")}
            <input required minLength={3} value={form.full_name} onChange={set("full_name")} />
          </label>
          <label>
            {t("drivers.license")}
            <input required minLength={3} value={form.license_number} onChange={set("license_number")} />
          </label>
          <label>
            {t("drivers.categories")}
            <input required value={form.license_categories} onChange={set("license_categories")} />
          </label>
          <label>
            {t("drivers.validTo")}
            <input type="date" required value={form.license_valid_to} onChange={set("license_valid_to")} />
          </label>
          <label>
            {t("drivers.account")}
            <select value={form.user_id} onChange={set("user_id")}>
              <option value="">{t("drivers.noAccount")}</option>
              {(options?.users ?? []).map((u) => (
                <option key={u.id} value={u.id}>
                  {u.full_name}
                </option>
              ))}
            </select>
          </label>
          {form.id !== null && (
            <label className="checkbox">
              <input type="checkbox" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })} />
              {t("drivers.active")}
            </label>
          )}
          <div className="actions wide">
            <button type="submit">{t("drivers.save")}</button>
            <button type="button" className="secondary" onClick={() => setForm(null)}>
              {t("drivers.cancel")}
            </button>
          </div>
        </form>
      )}
      {rows === null ? (
        <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("drivers.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("drivers.name")}</th>
                <th>{t("drivers.license")}</th>
                <th>{t("drivers.validTo")}</th>
                <th>{t("drivers.account")}</th>
                {canManage && <th />}
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id} className={r.is_active ? undefined : "inactive"}>
                  <td>
                    <strong>{r.full_name}</strong> {!r.is_active && <span className="badge">{t("drivers.inactive")}</span>}
                  </td>
                  <td>
                    {r.license_number}
                    <div className="muted small">{r.license_categories}</div>
                  </td>
                  <td>
                    {format.dateTime(toDate(r.license_valid_to), "short")}
                    {r.license_expired && <span className="badge danger">{t("drivers.expired")}</span>}
                  </td>
                  <td>{r.email ?? t("drivers.noAccount")}</td>
                  {canManage && (
                    <td>
                      <button
                        type="button"
                        className="secondary small"
                        onClick={() => setForm({
                          id: r.id, organization_id: String(r.organization_id), full_name: r.full_name, license_number: r.license_number,
                          license_categories: r.license_categories, license_valid_to: r.license_valid_to, user_id: r.user_id ? String(r.user_id) : "", is_active: r.is_active,
                        })}
                      >
                        {t("drivers.edit")}
                      </button>
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}
