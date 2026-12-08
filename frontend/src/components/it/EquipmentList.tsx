"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ASSET_STATUSES } from "@/lib/assets";
import { ApiError } from "@/lib/auth";
import { IT_TYPES, EQUIPMENT_VIEWS, itApi, type EquipmentSummary, type EquipmentView, type ItOptions } from "@/lib/it";
import { AssetBadge } from "../assets/AssetNav";
import { Alerts, toDate } from "../common/ui";
import { useSession } from "../useSession";
import { CriticalityBadge, ItNav } from "./ItNav";


/** Registre du matériel informatique : vues, filtres (type, statut, site) et recherche (nom d'hôte, IP, agent…). */
export function EquipmentList({ view, itType }: { view: EquipmentView; itType?: string }) {
  const t = useTranslations("It");
  const ta = useTranslations("Assets");
  const format = useFormatter();
  const ctx = useSession();
  const [type, setType] = useState(itType ?? "");
  const [status, setStatus] = useState("");
  const [site, setSite] = useState<number | "">("");
  const [q, setQ] = useState("");
  const [options, setOptions] = useState<ItOptions | null>(null);
  const [rows, setRows] = useState<EquipmentSummary[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    itApi.options(ctx).then(setOptions).catch(() => undefined);
  }, [ctx]);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    const timer = setTimeout(() => {
      itApi
        .equipment(ctx, { view, it_type: type, status, site_id: site, q: q.trim() })
        .then((r) => {
          setRows(r.data);
          setCursor(r.next_cursor);
        })
        .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }, q ? 300 : 0);
    return () => clearTimeout(timer);
  }, [ctx, view, type, status, site, q, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  async function loadMore() {
    if (!cursor) return;
    const r = await itApi.equipment(session, { view, it_type: type, status, site_id: site, q: q.trim(), cursor });
    setRows((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  return (
    <>
      <ItNav user={session.user} current="equipment" />
      <h1>{t(`equipment.views.${view}`)}</h1>
      <p className="muted">{t(`equipment.viewIntro.${view}`, { days: options?.expiry_alert_days ?? 60 })}</p>

      <nav className="tabs" aria-label={t("equipment.viewsLabel")}>
        {EQUIPMENT_VIEWS.map((v) => (
          <Link key={v} href={v === "all" ? "/it/equipment" : `/it/equipment?view=${v}`} aria-current={v === view ? "page" : undefined}>
            {t(`equipment.tabs.${v}`)}
          </Link>
        ))}
      </nav>

      <div className="filters">
        <label>
          {t("equipment.search")}
          <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("equipment.searchPlaceholder")} />
        </label>
        <label>
          {t("equipment.type")}
          <select value={type} onChange={(e) => setType(e.target.value)}>
            <option value="">{t("equipment.allTypes")}</option>
            {IT_TYPES.map((x) => (
              <option key={x} value={x}>
                {t(`type.${x}`)}
              </option>
            ))}
          </select>
        </label>
        <label>
          {t("equipment.status")}
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("equipment.allStatuses")}</option>
            {ASSET_STATUSES.map((s) => (
              <option key={s} value={s}>
                {ta(`status.${s}`)}
              </option>
            ))}
          </select>
        </label>
        {options && options.sites.length > 1 && (
          <label>
            {t("equipment.site")}
            <select value={site} onChange={(e) => setSite(e.target.value ? Number(e.target.value) : "")}>
              <option value="">{t("equipment.allSites")}</option>
              {options.sites.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.code} – {s.name}
                </option>
              ))}
            </select>
          </label>
        )}
      </div>

      <Alerts error={error} />
      {rows === null ? (
        !error && <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("equipment.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("equipment.device")}</th>
                <th>{t("equipment.network")}</th>
                <th>{t("equipment.location")}</th>
                <th>{t("equipment.assignedTo")}</th>
                <th>{t("equipment.warranty")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id}>
                  <td>
                    <Link href={`/it/equipment/${r.id}`}>
                      <strong>{r.designation}</strong>
                    </Link>
                    <div className="muted small">
                      {t(`type.${r.it_type}`)} · {[r.brand, r.model].filter(Boolean).join(" ")} · {r.inventory_number}
                    </div>
                    <div>
                      <AssetBadge status={r.status} /> {(r.criticality === "HAUTE" || r.criticality === "CRITIQUE") && <CriticalityBadge value={r.criticality} />}
                    </div>
                  </td>
                  <td>
                    {r.hostname ?? "—"}
                    {r.ip_address && <div className="muted small">{r.ip_address}</div>}
                    {r.operating_system && <div className="muted small">{r.operating_system}</div>}
                  </td>
                  <td>
                    {r.site.code}
                    {r.location_detail && <div className="muted small">{r.location_detail}</div>}
                  </td>
                  <td>{r.assigned_to ?? "—"}</td>
                  <td className="nowrap">{r.warranty_end ? format.dateTime(toDate(r.warranty_end), "short") : "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {cursor && (
        <p>
          <button type="button" className="secondary" onClick={loadMore}>
            {t("equipment.loadMore")}
          </button>
        </p>
      )}
    </>
  );
}
