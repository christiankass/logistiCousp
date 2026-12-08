"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { LICENSE_VIEWS, itApi, type LicenseSummary, type LicenseView } from "@/lib/it";
import { Alerts, Badge, toDate } from "../common/ui";
import { useSession } from "../useSession";
import { ExpiryBadge, ItNav } from "./ItNav";


/** Registre des licences logicielles : postes utilisés, échéances à renouveler. */
export function LicenseList({ view }: { view: LicenseView }) {
  const t = useTranslations("It");
  const format = useFormatter();
  const ctx = useSession();
  const [q, setQ] = useState("");
  const [rows, setRows] = useState<LicenseSummary[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [canCreate, setCanCreate] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    const timer = setTimeout(() => {
      itApi
        .licenses(ctx, { view, q: q.trim() })
        .then((r) => {
          setRows(r.data);
          setCursor(r.next_cursor);
          setCanCreate(r.can.create);
        })
        .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }, q ? 300 : 0);
    return () => clearTimeout(timer);
  }, [ctx, view, q, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  async function loadMore() {
    if (!cursor) return;
    const r = await itApi.licenses(session, { view, q: q.trim(), cursor });
    setRows((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  return (
    <>
      <ItNav user={session.user} current="licenses" />
      <div className="section-head">
        <h1>{t(`licenses.views.${view}`)}</h1>
        {canCreate && (
          <Link href="/it/licenses/new" className="button-link">
            {t("licenses.new")}
          </Link>
        )}
      </div>
      <p className="muted">{t("licenses.intro")}</p>
      <nav className="tabs" aria-label={t("licenses.viewsLabel")}>
        {LICENSE_VIEWS.map((v) => (
          <Link key={v} href={v === "all" ? "/it/licenses" : `/it/licenses?view=${v}`} aria-current={v === view ? "page" : undefined}>
            {t(`licenses.tabs.${v}`)}
          </Link>
        ))}
      </nav>
      <div className="filters">
        <label>
          {t("licenses.search")}
          <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("licenses.searchPlaceholder")} />
        </label>
      </div>
      <Alerts error={error} />
      {rows === null ? (
        !error && <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("licenses.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("licenses.software")}</th>
                <th>{t("licenses.type")}</th>
                <th className="center">{t("licenses.seats")}</th>
                <th>{t("licenses.validTo")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => {
                const full = r.seats !== null && r.seats_used >= r.seats;
                return (
                  <tr key={r.id}>
                    <td>
                      <Link href={`/it/licenses/${r.id}`}>
                        <strong>{r.name}</strong>
                      </Link>
                      {r.version && ` ${r.version}`}
                      <div className="muted small">
                        {[r.publisher, r.number, r.supplier?.name].filter(Boolean).join(" · ")}
                      </div>
                      {!r.is_active && <Badge>{t("licenses.inactive")}</Badge>}
                    </td>
                    <td>{t(`licenseType.${r.license_type}`)}</td>
                    <td className="center nowrap">
                      {r.seats === null ? t("licenses.unlimited", { used: r.seats_used }) : `${r.seats_used} / ${r.seats}`}
                      {full && (
                        <div>
                          <Badge tone="warn">{t("licenses.full")}</Badge>
                        </div>
                      )}
                    </td>
                    <td className="nowrap">
                      {r.valid_to ? format.dateTime(toDate(r.valid_to), "short") : "—"} <ExpiryBadge expiry={r.expiry} />
                    </td>
                  </tr>
                );
              })}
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
