"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { itApi, type MyEquipment as Mine } from "@/lib/it";
import { AssetBadge } from "../assets/AssetNav";
import { Alerts, toDate } from "../common/ui";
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

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  return (
    <>
      <ItNav user={session.user} current="mine" />
      <header className="page-head">
        <h1>{t("mine.title")}</h1>
        <p className="muted">{t("mine.intro")}</p>
      </header>
      <Alerts error={error} />
      {data === null ? (
        !error && <p className="muted">{t("loading")}</p>
      ) : (
        <div className="stack">
          <h2 className="section-title">{t("mine.equipment")}</h2>
          {data.equipment.length === 0 ? (
            <p className="muted">{t("mine.noEquipment")}</p>
          ) : (
            <div className="grid">
              {data.equipment.map((e) => (
                <section key={e.id} className="card">
                  <h3>
                    {e.designation} <AssetBadge status={e.status} />
                  </h3>
                  <p className="muted small">
                    {t(`type.${e.it_type}`)} ·{" "}
                    {[e.brand, e.model].filter(Boolean).join(" ")}
                  </p>
                  <p className="small">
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
                      <Link
                        href={`/maintenance/new?asset=${e.id}`}
                        className="button-link secondary"
                      >
                        {t("detail.reportFault")}
                      </Link>
                    )}
                </section>
              ))}
            </div>
          )}

          <h2 className="section-title">{t("mine.licenses")}</h2>
          {data.licenses.length === 0 ? (
            <p className="muted">{t("mine.noLicense")}</p>
          ) : (
            <ul className="history">
              {data.licenses.map((l, n) => (
                <li key={`${l.id}-${n}`}>
                  <strong>{l.name}</strong> {l.version}{" "}
                  <span className="muted small">
                    {[
                      l.publisher,
                      l.on_equipment &&
                        t("mine.onDevice", { number: l.on_equipment }),
                    ]
                      .filter(Boolean)
                      .join(" · ")}
                  </span>
                  {l.valid_to && (
                    <div className="small">
                      {t("detail.until", {
                        date: format.dateTime(toDate(l.valid_to), "short"),
                      })}{" "}
                      <ExpiryBadge expiry={l.expiry} />
                    </div>
                  )}
                </li>
              ))}
            </ul>
          )}
          <p className="muted small">{t("mine.help")}</p>
        </div>
      )}
    </>
  );
}
