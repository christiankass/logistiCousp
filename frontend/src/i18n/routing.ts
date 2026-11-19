import { defineRouting } from "next-intl/routing";

// SIGLS est toujours bilingue : français (par défaut) et anglais.
export const routing = defineRouting({
  locales: ["fr", "en"],
  defaultLocale: "fr",
  localePrefix: "always",
});

export type Locale = (typeof routing.locales)[number];

/** Langue valide à partir d'un segment d'URL, repli sur le français. */
export function resolveLocale(value: string | undefined): Locale {
  return routing.locales.includes(value as Locale) ? (value as Locale) : routing.defaultLocale;
}
