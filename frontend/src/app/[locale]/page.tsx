import { getFormatter, getTranslations, setRequestLocale } from "next-intl/server";
import { ApiStatus } from "@/components/ApiStatus";
import { resolveLocale } from "@/i18n/routing";

type Props = { params: Promise<{ locale: string }> };

const MODULES = ["stock", "transfers", "inventories", "alerts", "offline"] as const;

export default async function HomePage({ params }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  const t = await getTranslations("Home");
  const format = await getFormatter();
  const sample = new Date("2027-01-04T08:30:00Z");

  return (
    <>
      <section className="hero">
        <h1>{t("welcome")}</h1>
        <p>{t("intro")}</p>
      </section>

      <div className="grid">
        <section className="card">
          <h2>{t("modulesTitle")}</h2>
          <ul>
            {MODULES.map((m) => (
              <li key={m}>{t(`modules.${m}`)}</li>
            ))}
          </ul>
        </section>

        <ApiStatus />

        <section className="card">
          <h2>{t("formatsTitle")}</h2>
          <p>{t("formatDate", { date: format.dateTime(sample, "withTime") })}</p>
          <p>{t("formatQuantity", { quantity: format.number(1234.5, "quantity") })}</p>
          <p>{t("formatAmount", { usd: format.number(1500, "usd"), cdf: format.number(2850000, "cdf") })}</p>
        </section>
      </div>
    </>
  );
}
