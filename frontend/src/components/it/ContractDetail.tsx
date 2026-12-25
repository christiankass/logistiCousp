"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { itApi, type ContractDetail as Detail } from "@/lib/it";
import { toDate } from "@/lib/date";
import { AssetBadge } from "../assets/AssetNav";
import { Alerts, Badge, ButtonGroup, ButtonLink, Card, CardGrid, Fact, Facts, List, PageTitle, SectionTitle, TextLink } from "../ui";
import { useSession } from "../useSession";
import { ExpiryBadge, ItNav } from "./ItNav";

/** Fiche d'un contrat : échéance, niveau de service, contact du support et matériel couvert. */
export function ContractDetail({ id }: { id: number }) {
  const t = useTranslations("It");
  const format = useFormatter();
  const ctx = useSession();
  const [d, setDetail] = useState<Detail | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    itApi.getContract(ctx, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, id, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;
  if (d === null) {
    return (
      <>
        <ItNav user={session.user} current="contracts" />
        {error ? <Alerts error={error} /> : <p className="text-muted">{t("loading")}</p>}
      </>
    );
  }
  const date = (v: string) => format.dateTime(toDate(v), "short");

  return (
    <>
      <ItNav user={session.user} current="contracts" />
      <p>
        <TextLink href="/it/contracts">← {t("contracts.back")}</TextLink>
      </p>
      <PageTitle>
        {d.title} <ExpiryBadge expiry={d.expiry} /> {!d.is_active && <Badge>{t("contracts.inactive")}</Badge>}
      </PageTitle>
      <p className="text-muted">
        {d.number} · {t(`contractType.${d.contract_type}`)}
      </p>
      <CardGrid>
        <Card>
          <SectionTitle>{t("contracts.facts")}</SectionTitle>
          <Facts>
            <Fact label={t("contracts.supplier")}>{d.supplier?.name ?? "—"}</Fact>
            {d.supplier_reference && <Fact label={t("contractForm.reference")}>{d.supplier_reference}</Fact>}
            <Fact label={t("contractForm.start")}>{date(d.start_date)}</Fact>
            <Fact label={t("contractForm.end")}>{date(d.end_date)}</Fact>
            <Fact label={t("contractForm.serviceLevel")}>{d.service_level ?? "—"}</Fact>
            <Fact label={t("contractForm.contact")}>{d.support_contact ?? "—"}</Fact>
            <Fact label={t("contractForm.cost")}>{d.cost === null ? "—" : format.number(d.cost, { style: "currency", currency: d.currency })}</Fact>
            <Fact label={t("form.purchaseOrder")}>
              {d.purchase_order ? <TextLink href={`/procurement/orders/${d.purchase_order.id}`}>{d.purchase_order.number}</TextLink> : "—"}
            </Fact>
          </Facts>
          {d.notes && <p className="text-sm">{d.notes}</p>}
          {d.can.edit && (
            <ButtonGroup>
              <ButtonLink href={`/it/contracts/${d.id}/edit`} variant="secondary">
                {t("detail.edit")}
              </ButtonLink>
            </ButtonGroup>
          )}
        </Card>
        <Card>
          <SectionTitle>{t("contractForm.covered", { n: d.assets.length })}</SectionTitle>
          {d.assets.length === 0 ? (
            <p className="text-muted">{t("contracts.noAsset")}</p>
          ) : (
            <List>
              {d.assets.map((a) => (
                <li key={a.id}>
                  <TextLink href={`/it/equipment/${a.id}`}>
                    <strong>{a.hostname ?? a.inventory_number}</strong>
                  </TextLink>{" "}
                  <AssetBadge status={a.status} />
                  <div className="text-sm text-muted">
                    {t(`type.${a.it_type}`)} · {a.designation}
                  </div>
                </li>
              ))}
            </List>
          )}
        </Card>
      </CardGrid>
    </>
  );
}
