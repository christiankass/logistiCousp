"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { itApi, type ContractDetail as Detail } from "@/lib/it";
import { AssetBadge } from "../assets/AssetNav";
import { Alerts, Badge, Fact, toDate } from "../common/ui";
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

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;
  if (d === null) {
    return (
      <>
        <ItNav user={session.user} current="contracts" />
        {error ? <Alerts error={error} /> : <p className="muted">{t("loading")}</p>}
      </>
    );
  }
  const date = (v: string) => format.dateTime(toDate(v), "short");

  return (
    <>
      <ItNav user={session.user} current="contracts" />
      <p>
        <Link href="/it/contracts">← {t("contracts.back")}</Link>
      </p>
      <h1>
        {d.title} <ExpiryBadge expiry={d.expiry} /> {!d.is_active && <Badge>{t("contracts.inactive")}</Badge>}
      </h1>
      <p className="muted">
        {d.number} · {t(`contractType.${d.contract_type}`)}
      </p>
      <div className="grid">
        <section className="card">
          <h2>{t("contracts.facts")}</h2>
          <dl className="facts">
            <Fact label={t("contracts.supplier")}>{d.supplier?.name ?? "—"}</Fact>
            {d.supplier_reference && <Fact label={t("contractForm.reference")}>{d.supplier_reference}</Fact>}
            <Fact label={t("contractForm.start")}>{date(d.start_date)}</Fact>
            <Fact label={t("contractForm.end")}>{date(d.end_date)}</Fact>
            <Fact label={t("contractForm.serviceLevel")}>{d.service_level ?? "—"}</Fact>
            <Fact label={t("contractForm.contact")}>{d.support_contact ?? "—"}</Fact>
            <Fact label={t("contractForm.cost")}>{d.cost === null ? "—" : format.number(d.cost, { style: "currency", currency: d.currency })}</Fact>
            <Fact label={t("form.purchaseOrder")}>
              {d.purchase_order ? <Link href={`/procurement/orders/${d.purchase_order.id}`}>{d.purchase_order.number}</Link> : "—"}
            </Fact>
          </dl>
          {d.notes && <p className="small">{d.notes}</p>}
          {d.can.edit && (
            <p className="actions">
              <Link href={`/it/contracts/${d.id}/edit`} className="button-link secondary">
                {t("detail.edit")}
              </Link>
            </p>
          )}
        </section>
        <section className="card">
          <h2>{t("contractForm.covered", { n: d.assets.length })}</h2>
          {d.assets.length === 0 ? (
            <p className="muted">{t("contracts.noAsset")}</p>
          ) : (
            <ul className="history">
              {d.assets.map((a) => (
                <li key={a.id}>
                  <Link href={`/it/equipment/${a.id}`}>
                    <strong>{a.hostname ?? a.inventory_number}</strong>
                  </Link>{" "}
                  <AssetBadge status={a.status} />
                  <div className="muted small">
                    {t(`type.${a.it_type}`)} · {a.designation}
                  </div>
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>
    </>
  );
}
