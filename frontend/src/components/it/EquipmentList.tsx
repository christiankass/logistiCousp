"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ASSET_STATUSES } from "@/lib/assets";
import { ApiError } from "@/lib/auth";
import { IT_TYPES, EQUIPMENT_VIEWS, itApi, type EquipmentSummary, type EquipmentView, type ItOptions } from "@/lib/it";
import { toDate } from "@/lib/date";
import { AssetBadge } from "../assets/AssetNav";
import { Alerts, Button, Field, FilterBar, Input, PageTitle, Select, Tab, Table, Tabs, Td, TextLink, Th, Tr } from "../ui";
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

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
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
      <PageTitle>{t(`equipment.views.${view}`)}</PageTitle>
      <p className="text-muted">{t(`equipment.viewIntro.${view}`, { days: options?.expiry_alert_days ?? 60 })}</p>

      <Tabs aria-label={t("equipment.viewsLabel")}>
        {EQUIPMENT_VIEWS.map((v) => (
          <Tab key={v} href={v === "all" ? "/it/equipment" : `/it/equipment?view=${v}`} aria-current={v === view ? "page" : undefined}>
            {t(`equipment.tabs.${v}`)}
          </Tab>
        ))}
      </Tabs>

      <FilterBar>
        <Field>
          {t("equipment.search")}
          <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("equipment.searchPlaceholder")} />
        </Field>
        <Field>
          {t("equipment.type")}
          <Select value={type} onChange={(e) => setType(e.target.value)}>
            <option value="">{t("equipment.allTypes")}</option>
            {IT_TYPES.map((x) => (
              <option key={x} value={x}>
                {t(`type.${x}`)}
              </option>
            ))}
          </Select>
        </Field>
        <Field>
          {t("equipment.status")}
          <Select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">{t("equipment.allStatuses")}</option>
            {ASSET_STATUSES.map((s) => (
              <option key={s} value={s}>
                {ta(`status.${s}`)}
              </option>
            ))}
          </Select>
        </Field>
        {options && options.sites.length > 1 && (
          <Field>
            {t("equipment.site")}
            <Select value={site} onChange={(e) => setSite(e.target.value ? Number(e.target.value) : "")}>
              <option value="">{t("equipment.allSites")}</option>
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
        !error && <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("equipment.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("equipment.device")}</Th>
              <Th>{t("equipment.network")}</Th>
              <Th>{t("equipment.location")}</Th>
              <Th>{t("equipment.assignedTo")}</Th>
              <Th>{t("equipment.warranty")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <Tr key={r.id}>
                <Td>
                  <TextLink href={`/it/equipment/${r.id}`}>
                    <strong>{r.designation}</strong>
                  </TextLink>
                  <div className="text-xs text-muted">
                    {t(`type.${r.it_type}`)} · {[r.brand, r.model].filter(Boolean).join(" ")} · {r.inventory_number}
                  </div>
                  <div>
                    <AssetBadge status={r.status} /> {(r.criticality === "HAUTE" || r.criticality === "CRITIQUE") && <CriticalityBadge value={r.criticality} />}
                  </div>
                </Td>
                <Td>
                  {r.hostname ?? "—"}
                  {r.ip_address && <div className="text-xs text-muted">{r.ip_address}</div>}
                  {r.operating_system && <div className="text-xs text-muted">{r.operating_system}</div>}
                </Td>
                <Td>
                  {r.site.code}
                  {r.location_detail && <div className="text-xs text-muted">{r.location_detail}</div>}
                </Td>
                <Td>{r.assigned_to ?? "—"}</Td>
                <Td className="whitespace-nowrap">{r.warranty_end ? format.dateTime(toDate(r.warranty_end), "short") : "—"}</Td>
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
      {cursor && (
        <p>
          <Button type="button" variant="secondary" onClick={loadMore}>
            {t("equipment.loadMore")}
          </Button>
        </p>
      )}
    </>
  );
}
