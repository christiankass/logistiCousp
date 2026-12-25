"use client";

import { useLocale, useTranslations } from "next-intl";
import { Link, usePathname } from "@/i18n/navigation";
import { routing } from "@/i18n/routing";

export function LanguageSwitcher() {
  const t = useTranslations("Language");
  const locale = useLocale();
  const pathname = usePathname();

  return (
    <nav aria-label={t("label")} className="inline-flex rounded-full border border-line p-0.5">
      {routing.locales.map((l) => (
        <Link
          key={l}
          href={pathname}
          locale={l}
          lang={l}
          aria-current={l === locale ? "true" : undefined}
          className="rounded-full px-2.5 py-1 text-sm text-muted transition-colors hover:text-accent focus-visible:outline-2 focus-visible:outline-accent aria-[current=true]:bg-accent aria-[current=true]:text-white"
          title={t("switchTo", { language: t(l) })}
        >
          <span className="max-lg:sr-only">{t(l)}</span>
          <span className="lg:hidden" aria-hidden="true">{l.toUpperCase()}</span>
        </Link>
      ))}
    </nav>
  );
}
