"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { LICENSE_VIEWS, itApi, type LicenseSummary, type LicenseView } from "@/lib/it";
import { toDate } from "@/lib/date";
import { Alerts, Badge, Button, ButtonLink, Field, FilterBar, Input, PageTitle, Tab, Table, Tabs, Td, TextLink, Th, Tr } from "../ui";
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

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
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
      <div className="flex items-baseline justify-between gap-4">
        <PageTitle>{t(`licenses.views.${view}`)}</PageTitle>
        {canCreate && (
          <ButtonLink href="/it/licenses/new">
            {t("licenses.new")}
          </ButtonLink>
        )}
      </div>
      <p className="text-muted">{t("licenses.intro")}</p>
      <Tabs aria-label={t("licenses.viewsLabel")}>
        {LICENSE_VIEWS.map((v) => (
          <Tab key={v} href={v === "all" ? "/it/licenses" : `/it/licenses?view=${v}`} aria-current={v === view ? "page" : undefined}>
            {t(`licenses.tabs.${v}`)}
          </Tab>
        ))}
      </Tabs>
      <FilterBar>
        <Field>
          {t("licenses.search")}
          <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("licenses.searchPlaceholder")} />
        </Field>
      </FilterBar>
      <Alerts error={error} />
      {rows === null ? (
        !error && <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("licenses.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("licenses.software")}</Th>
              <Th>{t("licenses.type")}</Th>
              <Th align="center">{t("licenses.seats")}</Th>
              <Th>{t("licenses.validTo")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((r) => {
              const full = r.seats !== null && r.seats_used >= r.seats;
              return (
                <Tr key={r.id}>
                  <Td>
                    <TextLink href={`/it/licenses/${r.id}`}>
                      <strong>{r.name}</strong>
                    </TextLink>
                    {r.version && ` ${r.version}`}
                    <div className="text-xs text-muted">
                      {[r.publisher, r.number, r.supplier?.name].filter(Boolean).join(" · ")}
                    </div>
                    {!r.is_active && <Badge>{t("licenses.inactive")}</Badge>}
                  </Td>
                  <Td>{t(`licenseType.${r.license_type}`)}</Td>
                  <Td align="center" className="whitespace-nowrap">
                    {r.seats === null ? t("licenses.unlimited", { used: r.seats_used }) : `${r.seats_used} / ${r.seats}`}
                    {full && (
                      <div>
                        <Badge tone="warn">{t("licenses.full")}</Badge>
                      </div>
                    )}
                  </Td>
                  <Td className="whitespace-nowrap">
                    {r.valid_to ? format.dateTime(toDate(r.valid_to), "short") : "—"} <ExpiryBadge expiry={r.expiry} />
                  </Td>
                </Tr>
              );
            })}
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
