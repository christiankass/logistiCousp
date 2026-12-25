"use client";

import { useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { useRouter } from "@/i18n/navigation";
import { ASSET_STATUSES, assetsApi, type AssetOptions, type AssetSummary, type AssetView } from "@/lib/assets";
import { ApiError } from "@/lib/auth";
import { Alerts, Button, Field, FilterBar, Input, PageTitle, Select, Table, Td, TextLink, Th, Tr } from "../ui";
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

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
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
      <PageTitle>{t(`views.${view}`)}</PageTitle>
      <p className="text-muted">{t(`viewIntro.${view}`)}</p>

      <FilterBar
        as="form"
        onSubmit={(e) => {
          e.preventDefault();
          if (code.trim()) void openCode();
        }}
      >
        <Field>
          {t("list.scan")}
          <Input value={code} onChange={(e) => setCode(e.target.value)} placeholder={t("list.scanPlaceholder")} />
        </Field>
        <Button type="submit" variant="secondary" disabled={!code.trim()}>
          {t("list.open")}
        </Button>
      </FilterBar>

      <FilterBar>
        <Field>
          {t("list.search")}
          <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("list.searchPlaceholder")} />
        </Field>
        <Field>
          {t("list.statusFilter")}
          <Select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("list.allStatuses")}</option>
            {ASSET_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`status.${s}`)}
              </option>
            ))}
          </Select>
        </Field>
        {options && options.sites.length > 1 && (
          <Field>
            {t("list.siteFilter")}
            <Select value={site} onChange={(e) => setSite(e.target.value ? Number(e.target.value) : "")}>
              <option value="">{t("list.allSites")}</option>
              {options.sites.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.code} – {s.name}
                </option>
              ))}
            </Select>
          </Field>
        )}
      </FilterBar>

      <Alerts error={error} />
      {rows === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("list.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("list.number")}</Th>
              <Th>{t("list.designation")}</Th>
              <Th>{t("list.site")}</Th>
              <Th>{t("list.assignedTo")}</Th>
              <Th>{t("list.condition")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <Tr key={r.id}>
                <Td>
                  <TextLink href={`/assets/${r.id}`}>
                    <strong>{r.inventory_number}</strong>
                  </TextLink>
                  <div>
                    <AssetBadge status={r.status} />
                  </div>
                </Td>
                <Td>
                  {r.designation}
                  <div className="text-xs text-muted">
                    {[r.category.name, r.brand, r.model].filter(Boolean).join(" · ")}
                  </div>
                </Td>
                <Td>
                  {r.site.code}
                  {r.location_detail && <div className="text-xs text-muted">{r.location_detail}</div>}
                </Td>
                <Td>{r.assigned_to ?? "—"}</Td>
                <Td>{t(`condition.${r.condition}`)}</Td>
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
      {cursor && (
        <p>
          <Button type="button" variant="secondary" onClick={loadMore}>
            {t("list.loadMore")}
          </Button>
        </p>
      )}
    </>
  );
}
