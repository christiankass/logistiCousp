"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { ApiError } from "@/lib/auth";
import { biApi, REPORTS, type DashboardOptions, type Filters, type ReportCode, type Summary } from "@/lib/bi";
import { toDate } from "@/lib/date";
import { Alerts, Button, ButtonGroup, Card, CardGrid, Field, FormGrid, Input, PageTitle, SectionTitle, Select, Table, Td, Th, Tr } from "../ui";
import { IndicatorCard } from "./IndicatorCard";
import { useSession } from "../useSession";

const FILTER_KEYS = ["organization_id", "province_id", "site_id", "warehouse_id", "department_id", "category_id"] as const;

/** Tableau de bord des indicateurs (§5.7), filtres et exports CSV / Excel. */
export function ReportsDashboard() {
  const t = useTranslations("Reports");
  const format = useFormatter();
  const ctx = useSession();
  const [options, setOptions] = useState<DashboardOptions | null>(null);
  const [draft, setDraft] = useState<Filters>({});
  const [filters, setFilters] = useState<Filters>({});
  const [summary, setSummary] = useState<Summary | null>(null);
  const [canExport, setCanExport] = useState(false);
  const [stockDate, setStockDate] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState<string | null>(null);

  const fail = (e: unknown) => setError(e instanceof ApiError ? e.userMessage : t("networkError"));

  useEffect(() => {
    if (!ctx) return;
    biApi.options(ctx).then(setOptions).catch(fail);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ctx]);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    biApi.summary(ctx, filters).then((r) => {
      setSummary(r.data);
      setCanExport(r.can.export);
      setDraft((d) => ({ ...d, from: d.from || r.data.period.from, to: d.to || r.data.period.to }));
    }).catch(fail);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ctx, filters]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;

  const set = (key: keyof Filters) => (e: { target: { value: string } }) => setDraft((d) => ({ ...d, [key]: e.target.value }));
  const apply = (e: FormEvent) => {
    e.preventDefault();
    setFilters({ ...draft });
  };
  const exportFile = async (code: ReportCode, fmt: "csv" | "xlsx") => {
    setBusy(`${code}-${fmt}`);
    setError(null);
    setNotice(null);
    try {
      const name = await biApi.download(session, code, fmt, filters, code === "stock-at-date" ? stockDate || undefined : undefined);
      setNotice(t("exports.done", { name }));
    } catch (e) {
      fail(e);
    } finally {
      setBusy(null);
    }
  };

  const pct = (v: number | null) => (v === null ? "—" : format.number(v, { style: "percent", maximumFractionDigits: 1 }));
  const day = (v: string) => format.dateTime(toDate(v), "short");
  const org = draft.organization_id ? Number(draft.organization_id) : null;
  const sites = options?.sites.filter((s) => (org === null || s.organization_id === org) && (!draft.province_id || s.province_id === Number(draft.province_id))) ?? [];
  const warehouses = options?.warehouses.filter((w) => (org === null || w.organization_id === org) && (!draft.site_id || w.site_id === Number(draft.site_id))) ?? [];
  const lists = {
    organization_id: options?.organizations ?? [],
    province_id: options?.provinces ?? [],
    site_id: sites,
    warehouse_id: warehouses,
    department_id: options?.departments.filter((d) => org === null || d.organization_id === org) ?? [],
    category_id: options?.categories ?? [],
  };

  return (
    <>
      <PageTitle>{t("title")}</PageTitle>
      <p className="text-muted">{t("intro")}</p>

      <FormGrid card onSubmit={apply} aria-label={t("filters")}>
        <Field>
          {t("from")}
          <Input type="date" value={draft.from ?? ""} onChange={set("from")} />
        </Field>
        <Field>
          {t("to")}
          <Input type="date" value={draft.to ?? ""} onChange={set("to")} />
        </Field>
        {FILTER_KEYS.filter((k) => k !== "organization_id" || lists.organization_id.length > 1).map((k) => (
          <Field key={k}>
            {t(`filter.${k}`)}
            <Select value={draft[k] ?? ""} onChange={set(k)}>
              <option value="">{t("all")}</option>
              {lists[k].map((o) => (
                <option key={o.id} value={o.id}>
                  {k === "category_id" || k === "province_id" ? o.name : `${o.code} – ${o.name}`}
                </option>
              ))}
            </Select>
          </Field>
        ))}
        <ButtonGroup className="col-span-full">
          <Button type="submit">{t("apply")}</Button>{" "}
          <Button type="button" variant="secondary" onClick={() => { setDraft({}); setFilters({}); }}>
            {t("reset")}
          </Button>
        </ButtonGroup>
      </FormGrid>

      <Alerts notice={notice} error={error} />
      {summary === null ? (
        !error && <p className="text-muted">{t("loading")}</p>
      ) : (
        <>
          <p className="text-muted">{t("periodNote", { from: day(summary.period.from), to: day(summary.period.to) })}</p>
          <CardGrid dense>
            {summary.indicators.map((i) => (
              <IndicatorCard key={i.code} indicator={i} />
            ))}
          </CardGrid>

          <CardGrid>
            <Card>
              <SectionTitle>{t("costs.title")}</SectionTitle>
              {summary.costs.length === 0 ? (
                <p className="text-muted">{t("costs.empty")}</p>
              ) : (
                <Table plain>
                  <tbody>
                    {summary.costs.map((c) => (
                      <Tr key={`${c.component}-${c.currency}`}>
                        <Th scope="row">{t(`costs.${c.component}`)}</Th>
                        <Td align="right">{format.number(c.amount, { style: "currency", currency: c.currency })}</Td>
                      </Tr>
                    ))}
                  </tbody>
                </Table>
              )}
              <p className="text-sm text-muted">{t("costs.note")}</p>
            </Card>
            <Card>
              <SectionTitle>{t("consumption.title")}</SectionTitle>
              {summary.consumption.length === 0 ? (
                <p className="text-muted">{t("consumption.empty")}</p>
              ) : (
                <Table plain>
                  <thead>
                    <Tr>
                      <Th>{t("consumption.type")}</Th>
                      <Th align="right">{t("consumption.vehicles")}</Th>
                      <Th align="right">{t("consumption.rate")}</Th>
                    </Tr>
                  </thead>
                  <tbody>
                    {summary.consumption.map((c) => (
                      <Tr key={c.vehicle_type}>
                        <Td>{t(`vehicleType.${c.vehicle_type}`)}</Td>
                        <Td align="right">{c.vehicles}</Td>
                        <Td align="right">{c.l_per_100km === null ? "—" : format.number(c.l_per_100km, { maximumFractionDigits: 1 })}</Td>
                      </Tr>
                    ))}
                  </tbody>
                </Table>
              )}
            </Card>
          </CardGrid>

          <SectionTitle>{t("warehouses.title")}</SectionTitle>
          {summary.warehouses.length === 0 ? (
            <p className="text-muted">{t("warehouses.empty")}</p>
          ) : (
            <Table>
              <thead>
                <Tr>
                  <Th>{t("warehouses.warehouse")}</Th>
                  <Th align="right">{t("warehouses.references")}</Th>
                  <Th align="right">{t("warehouses.out")}</Th>
                  <Th align="right">{t("warehouses.availability")}</Th>
                  <Th align="right">{t("warehouses.value")}</Th>
                  <Th align="right">{t("warehouses.expiring")}</Th>
                </Tr>
              </thead>
              <tbody>
                {summary.warehouses.map((w) => (
                  <Tr key={w.id}>
                    <Td>
                      {w.organization_code} · {w.code}
                      <div className="text-xs text-muted">{w.name}</div>
                    </Td>
                    <Td align="right">{w.references}</Td>
                    <Td align="right">{w.out}</Td>
                    <Td align="right">{pct(w.availability)}</Td>
                    <Td align="right">{format.number(w.stock_value, "usd")}</Td>
                    <Td align="right">{format.number(w.expiring_value, "usd")}</Td>
                  </Tr>
                ))}
              </tbody>
            </Table>
          )}

          {canExport && (
            <Card>
              <SectionTitle>{t("exports.title")}</SectionTitle>
              <p className="text-sm text-muted">{t("exports.intro")}</p>
              {REPORTS.map((code) => (
                <div key={code} className="grid items-center gap-3 border-t border-line pt-3 sm:grid-cols-[1fr_auto_auto]">
                  <span>
                    <strong>{t(`exports.report.${code}`)}</strong>
                    <div className="text-sm text-muted">{t(`exports.hint.${code}`)}</div>
                  </span>
                  {code === "stock-at-date" ? (
                    <Field className="flex items-center gap-2 whitespace-nowrap">
                      {t("exports.date")}
                      <Input type="date" value={stockDate} onChange={(e) => setStockDate(e.target.value)} />
                    </Field>
                  ) : (
                    <span />
                  )}
                  <ButtonGroup>
                    {(["csv", "xlsx"] as const).map((fmt) => (
                      <Button key={fmt} type="button" variant="secondary" disabled={busy !== null} onClick={() => exportFile(code, fmt)}
                        aria-label={t("exports.download", { report: t(`exports.report.${code}`), format: t(`exports.format.${fmt}`) })}>
                        {busy === `${code}-${fmt}` ? t("exports.preparing") : t(`exports.format.${fmt}`)}
                      </Button>
                    ))}
                  </ButtonGroup>
                </div>
              ))}
            </Card>
          )}
        </>
      )}
    </>
  );
}
