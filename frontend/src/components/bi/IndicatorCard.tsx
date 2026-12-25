"use client";

import { useFormatter, useTranslations } from "next-intl";
import { tone, type Indicator } from "@/lib/bi";
import { Badge, StatCard } from "../ui";

/** Carte d'un indicateur (§5.7) : valeur, appréciation par rapport à la cible, détail. */
export function IndicatorCard({ indicator: i, compact = false }: { indicator: Indicator; compact?: boolean }) {
  const t = useTranslations("Reports");
  const format = useFormatter();

  const value = () => {
    if (i.value === null) return t("notAvailable");
    if (i.kind === "rate") return format.number(i.value, { style: "percent", maximumFractionDigits: 1 });
    if (i.kind === "money") return format.number(i.value, "usd");
    return t("days", { n: i.value });
  };
  const target = () => {
    if (i.target === null) return null;
    const v = i.kind === "rate" ? format.number(i.target, { style: "percent", maximumFractionDigits: 1 }) : t("days", { n: i.target });
    return t(i.better === "higher" ? "targetAtLeast" : "targetAtMost", { value: v });
  };
  const detail = () => {
    switch (i.code) {
      case "stock_availability": return t("detail.available", { n: i.numerator, total: i.denominator ?? 0 });
      case "stockout": return t("detail.out", { n: i.numerator, total: i.denominator ?? 0 });
      case "expiring_value": return t("detail.lots", { n: i.numerator });
      case "request_satisfaction": return t("detail.closed", { n: i.numerator });
      case "processing_time": return t("detail.delivered", { n: i.numerator });
      case "fefo_compliance": return t("detail.fefo", { n: i.numerator, total: i.denominator ?? 0 });
      case "fleet_availability": return t("detail.vehicles", { n: i.numerator, total: i.denominator ?? 0 });
      case "maintenance_rate": return t("detail.assets", { n: i.numerator, total: i.denominator ?? 0 });
    }
  };
  const quality = tone(i);

  return (
    <StatCard label={t(`indicator.${i.code}`)} value={value()} tone={i.value === null ? "muted" : undefined}>
      {quality && (
        <p>
          <Badge tone={quality}>{t(`tone.${quality}`)}</Badge>
        </p>
      )}
      <p className="text-sm">{detail()}</p>
      {target() && <p className="text-sm text-muted">{target()}</p>}
      {!compact && <p className="text-sm text-muted">{t(i.snapshot ? "snapshot" : "period")}</p>}
    </StatCard>
  );
}
