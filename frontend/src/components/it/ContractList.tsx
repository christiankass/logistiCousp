"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { CONTRACT_TYPES, CONTRACT_VIEWS, itApi, type ContractSummary, type ContractView } from "@/lib/it";
import { Alerts, Badge, toDate } from "../common/ui";
import { useSession } from "../useSession";
import { ExpiryBadge, ItNav } from "./ItNav";


/** Contrats de garantie, de support, de maintenance, d'hébergement et de connectivité. */
export function ContractList({ view }: { view: ContractView }) {
  const t = useTranslations("It");
  const format = useFormatter();
  const ctx = useSession();
  const [q, setQ] = useState("");
  const [type, setType] = useState("");
  const [rows, setRows] = useState<ContractSummary[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [canCreate, setCanCreate] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    const timer = setTimeout(() => {
      itApi
        .contracts(ctx, { view, contract_type: type, q: q.trim() })
        .then((r) => {
          setRows(r.data);
          setCursor(r.next_cursor);
          setCanCreate(r.can.create);
        })
        .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }, q ? 300 : 0);
    return () => clearTimeout(timer);
  }, [ctx, view, type, q, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  async function loadMore() {
    if (!cursor) return;
    const r = await itApi.contracts(session, { view, contract_type: type, q: q.trim(), cursor });
    setRows((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  return (
    <>
      <ItNav user={session.user} current="contracts" />
      <div className="section-head">
        <h1>{t(`contracts.views.${view}`)}</h1>
        {canCreate && (
          <Link href="/it/contracts/new" className="button-link">
            {t("contracts.new")}
          </Link>
        )}
      </div>
      <p className="muted">{t("contracts.intro")}</p>
      <nav className="tabs" aria-label={t("contracts.viewsLabel")}>
        {CONTRACT_VIEWS.map((v) => (
          <Link key={v} href={v === "all" ? "/it/contracts" : `/it/contracts?view=${v}`} aria-current={v === view ? "page" : undefined}>
            {t(`contracts.tabs.${v}`)}
          </Link>
        ))}
      </nav>
      <div className="filters">
        <label>
          {t("contracts.search")}
          <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("contracts.searchPlaceholder")} />
        </label>
        <label>
          {t("contracts.type")}
          <select value={type} onChange={(e) => setType(e.target.value)}>
            <option value="">{t("contracts.allTypes")}</option>
            {CONTRACT_TYPES.map((x) => (
              <option key={x} value={x}>
                {t(`contractType.${x}`)}
              </option>
            ))}
          </select>
        </label>
      </div>
      <Alerts error={error} />
      {rows === null ? (
        !error && <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("contracts.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("contracts.contract")}</th>
                <th>{t("contracts.supplier")}</th>
                <th className="center">{t("contracts.covered")}</th>
                <th>{t("contracts.endDate")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id}>
                  <td>
                    <Link href={`/it/contracts/${r.id}`}>
                      <strong>{r.title}</strong>
                    </Link>
                    <div className="muted small">
                      {t(`contractType.${r.contract_type}`)} · {r.number}
                    </div>
                    {r.service_level && <div className="small">{r.service_level}</div>}
                    {!r.is_active && <Badge>{t("contracts.inactive")}</Badge>}
                  </td>
                  <td>{r.supplier?.name ?? "—"}</td>
                  <td className="center">{r.assets_count}</td>
                  <td className="nowrap">
                    {format.dateTime(toDate(r.end_date), "short")} <ExpiryBadge expiry={r.expiry} />
                  </td>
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
