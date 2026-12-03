"use client";

import { useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link, useRouter } from "@/i18n/navigation";
import { ASSET_STATUSES, assetsApi, type AssetOptions, type AssetSummary, type AssetView } from "@/lib/assets";
import { ApiError } from "@/lib/auth";
import { Alerts } from "../common/ui";
import { useSession } from "../useSession";
import { AssetBadge, AssetNav } from "./AssetNav";

/** Registre des équipements : vues, filtres, recherche et accès par QR code. */
export function AssetList({ view }: { view: AssetView }) {
  const t = useTranslations("Assets");
  const ctx = useSession();
  const router = useRouter();
  const [status, setStatus] = useState("");
  const [site, setSite] = useState<number | "">("");
  const [q, setQ] = useState("");
  const [code, setCode] = useState("");
  const [options, setOptions] = useState<AssetOptions | null>(null);
  const [rows, setRows] = useState<AssetSummary[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    assetsApi.options(ctx).then(setOptions).catch(() => undefined);
  }, [ctx]);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    const timer = setTimeout(() => {
      assetsApi
        .list(ctx, { view, status, site_id: site, q: q.trim() })
        .then((r) => {
          setRows(r.data);
          setCursor(r.next_cursor);
        })
        .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }, q ? 300 : 0);
    return () => clearTimeout(timer);
  }, [ctx, view, status, site, q, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  async function loadMore() {
    if (!cursor) return;
    const r = await assetsApi.list(session, { view, status, site_id: site, q: q.trim(), cursor });
    setRows((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  async function openCode() {
    setError(null);
    try {
      const found = await assetsApi.lookup(session, code.trim());
      router.push(`/assets/${found.id}`);
    } catch (e) {
      setError(e instanceof ApiError && e.status === 404 ? t("list.notFound") : e instanceof ApiError ? e.userMessage : t("networkError"));
    }
  }

  return (
    <>
      <AssetNav user={session.user} current={view} />
      <h1>{t(`views.${view}`)}</h1>
      <p className="muted">{t(`viewIntro.${view}`)}</p>

      <form
        className="filters"
        onSubmit={(e) => {
          e.preventDefault();
          if (code.trim()) void openCode();
        }}
      >
        <label>
          {t("list.scan")}
          <input value={code} onChange={(e) => setCode(e.target.value)} placeholder={t("list.scanPlaceholder")} />
        </label>
        <button type="submit" className="secondary" disabled={!code.trim()}>
          {t("list.open")}
        </button>
      </form>

      <div className="filters">
        <label>
          {t("list.search")}
          <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("list.searchPlaceholder")} />
        </label>
        <label>
          {t("list.statusFilter")}
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("list.allStatuses")}</option>
            {ASSET_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`status.${s}`)}
              </option>
            ))}
          </select>
        </label>
        {options && options.sites.length > 1 && (
          <label>
            {t("list.siteFilter")}
            <select value={site} onChange={(e) => setSite(e.target.value ? Number(e.target.value) : "")}>
              <option value="">{t("list.allSites")}</option>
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
        <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("list.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("list.number")}</th>
                <th>{t("list.designation")}</th>
                <th>{t("list.site")}</th>
                <th>{t("list.assignedTo")}</th>
                <th>{t("list.condition")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id}>
                  <td>
                    <Link href={`/assets/${r.id}`}>
                      <strong>{r.inventory_number}</strong>
                    </Link>
                    <div>
                      <AssetBadge status={r.status} />
                    </div>
                  </td>
                  <td>
                    {r.designation}
                    <div className="muted small">
                      {[r.category.name, r.brand, r.model].filter(Boolean).join(" · ")}
                    </div>
                  </td>
                  <td>
                    {r.site.code}
                    {r.location_detail && <div className="muted small">{r.location_detail}</div>}
                  </td>
                  <td>{r.assigned_to ?? "—"}</td>
                  <td>{t(`condition.${r.condition}`)}</td>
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
