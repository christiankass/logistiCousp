"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { CONTRACT_TYPES, CONTRACT_VIEWS, itApi, type ContractSummary, type ContractView } from "@/lib/it";
import { toDate } from "@/lib/date";
import { Alerts, Badge, Button, ButtonLink, Field, FilterBar, Input, PageTitle, Select, Tab, Table, Tabs, Td, TextLink, Th, Tr } from "../ui";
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

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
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
      <div className="flex items-baseline justify-between gap-4">
        <PageTitle>{t(`contracts.views.${view}`)}</PageTitle>
        {canCreate && (
          <ButtonLink href="/it/contracts/new">
            {t("contracts.new")}
          </ButtonLink>
        )}
      </div>
      <p className="text-muted">{t("contracts.intro")}</p>
      <Tabs aria-label={t("contracts.viewsLabel")}>
        {CONTRACT_VIEWS.map((v) => (
          <Tab key={v} href={v === "all" ? "/it/contracts" : `/it/contracts?view=${v}`} aria-current={v === view ? "page" : undefined}>
            {t(`contracts.tabs.${v}`)}
          </Tab>
        ))}
      </Tabs>
      <FilterBar>
        <Field>
          {t("contracts.search")}
          <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("contracts.searchPlaceholder")} />
        </Field>
        <Field>
          {t("contracts.type")}
          <Select value={type} onChange={(e) => setType(e.target.value)}>
            <option value="">{t("contracts.allTypes")}</option>
            {CONTRACT_TYPES.map((x) => (
              <option key={x} value={x}>
                {t(`contractType.${x}`)}
              </option>
            ))}
          </Select>
        </Field>
      </FilterBar>
      <Alerts error={error} />
      {rows === null ? (
        !error && <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("contracts.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("contracts.contract")}</Th>
              <Th>{t("contracts.supplier")}</Th>
              <Th align="center">{t("contracts.covered")}</Th>
              <Th>{t("contracts.endDate")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <Tr key={r.id}>
                <Td>
                  <TextLink href={`/it/contracts/${r.id}`}>
                    <strong>{r.title}</strong>
                  </TextLink>
                  <div className="text-xs text-muted">
                    {t(`contractType.${r.contract_type}`)} · {r.number}
                  </div>
                  {r.service_level && <div className="text-xs">{r.service_level}</div>}
                  {!r.is_active && <Badge>{t("contracts.inactive")}</Badge>}
                </Td>
                <Td>{r.supplier?.name ?? "—"}</Td>
                <Td align="center">{r.assets_count}</Td>
                <Td className="whitespace-nowrap">
                  {format.dateTime(toDate(r.end_date), "short")} <ExpiryBadge expiry={r.expiry} />
                </Td>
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
