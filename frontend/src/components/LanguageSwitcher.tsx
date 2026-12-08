"use client";

import { useLocale, useTranslations } from "next-intl";
import { Link, usePathname } from "@/i18n/navigation";
import { routing } from "@/i18n/routing";

export function LanguageSwitcher() {
  const t = useTranslations("Language");
  const locale = useLocale();
  const pathname = usePathname();

  return (
    <nav aria-label={t("label")} className="lang-switcher">
      {routing.locales.map((l) => (
        <Link
          key={l}
          href={pathname}
          locale={l}
          lang={l}
          aria-current={l === locale ? "true" : undefined}
          title={t("switchTo", { language: t(l) })}
        >
          <span className="lang-full">{t(l)}</span>
          <span className="lang-code" aria-hidden="true">{l.toUpperCase()}</span>
        </Link>
      ))}
    </nav>
  );
}
