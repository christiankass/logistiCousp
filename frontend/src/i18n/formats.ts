import type { Formats } from "next-intl";

// Formats partagés : dates à l'heure du site, quantités à 3 décimales au plus,
// montants en francs congolais (CDF) ou en dollars (USD).
export const formats = {
  dateTime: {
    short: { day: "2-digit", month: "2-digit", year: "numeric" },
    withTime: { day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit" },
  },
  number: {
    quantity: { maximumFractionDigits: 3 },
    usd: { style: "currency", currency: "USD" },
    cdf: { style: "currency", currency: "CDF" },
  },
} satisfies Formats;

export const defaultTimeZone = "Africa/Kinshasa";
