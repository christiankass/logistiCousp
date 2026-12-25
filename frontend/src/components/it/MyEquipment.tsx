"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { itApi, type MyEquipment as Mine } from "@/lib/it";
import { toDate } from "@/lib/date";
import { AssetBadge } from "../assets/AssetNav";
import { Alerts, ButtonLink, Card, CardGrid, List, PageTitle, SectionTitle, SubTitle } from "../ui";
import { useSession } from "../useSession";
import { ExpiryBadge, ItNav } from "./ItNav";

/** « Mon matériel » : ce que l'agent connecté a reçu (ordinateur, téléphone…) et ses licences. */
export function MyEquipment() {
  const t = useTranslations("It");
  const format = useFormatter();
  const ctx = useSession();
  const [data, setData] = useState<Mine | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    itApi
      .mine(ctx)
      .then(setData)
      .catch((e) =>
        setError(e instanceof ApiError ? e.userMessage : t("networkError")),
      );
  }, [ctx, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;

  return (
    <>
      <ItNav user={session.user} current="mine" />
      <header className="space-y-1">
        <PageTitle>{t("mine.title")}</PageTitle>
        <p className="text-muted">{t("mine.intro")}</p>
      </header>
      <Alerts error={error} />
      {data === null ? (
        !error && <p className="text-muted">{t("loading")}</p>
      ) : (
        <div className="space-y-6">
          <SectionTitle>{t("mine.equipment")}</SectionTitle>
          {data.equipment.length === 0 ? (
            <p className="text-muted">{t("mine.noEquipment")}</p>
          ) : (
            <CardGrid>
              {data.equipment.map((e) => (
                <Card key={e.id}>
                  <SubTitle>
                    {e.designation} <AssetBadge status={e.status} />
                  </SubTitle>
                  <p className="text-sm text-muted">
                    {t(`type.${e.it_type}`)} ·{" "}
                    {[e.brand, e.model].filter(Boolean).join(" ")}
                  </p>
                  <p className="text-sm">
                    {e.hostname && (
                      <>
                        {t("form.hostname")} : <strong>{e.hostname}</strong>
                        <br />
                      </>
                    )}
                    {t("form.serial")} : {e.serial_number ?? "—"}
                    <br />
                    {t("mine.inventory")} : {e.inventory_number}
                  </p>
                  {data.can.report &&
                    (e.status === "AFFECTE" || e.status === "DISPONIBLE") && (
                      <ButtonLink
                        href={`/maintenance/new?asset=${e.id}`}
                        variant="secondary"
                      >
                        {t("detail.reportFault")}
                      </ButtonLink>
                    )}
                </Card>
              ))}
            </CardGrid>
          )}

          <SectionTitle>{t("mine.licenses")}</SectionTitle>
          {data.licenses.length === 0 ? (
            <p className="text-muted">{t("mine.noLicense")}</p>
          ) : (
            <List>
              {data.licenses.map((l, n) => (
                <li key={`${l.id}-${n}`}>
                  <strong>{l.name}</strong> {l.version}{" "}
                  <span className="text-sm text-muted">
                    {[
                      l.publisher,
                      l.on_equipment &&
                        t("mine.onDevice", { number: l.on_equipment }),
                    ]
                      .filter(Boolean)
                      .join(" · ")}
                  </span>
                  {l.valid_to && (
                    <div className="text-sm">
                      {t("detail.until", {
                        date: format.dateTime(toDate(l.valid_to), "short"),
                      })}{" "}
                      <ExpiryBadge expiry={l.expiry} />
                    </div>
                  )}
                </li>
              ))}
            </List>
          )}
          <p className="text-sm text-muted">{t("mine.help")}</p>
        </div>
      )}
    </>
  );
}
