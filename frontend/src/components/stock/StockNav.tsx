"use client";

import { useTranslations } from "next-intl";
import { Link, usePathname } from "@/i18n/navigation";
import type { Profile } from "@/lib/auth";
import { hasCapability } from "../useSession";

/** Onglets du module Stocks ; les actions n'apparaissent que si le rôle les permet. */
export function StockNav({ user }: { user: Profile }) {
  const t = useTranslations("Stock.nav");
  const pathname = usePathname();
  const tabs = [
    { href: "/stock", label: t("overview"), show: true },
    { href: "/stock/products", label: t("products"), show: true },
    { href: "/stock/movements", label: t("movements"), show: true },
    { href: "/stock/receipt", label: t("receipt"), show: hasCapability(user, "stock.receive") },
    { href: "/stock/issue", label: t("issue"), show: hasCapability(user, "stock.issue") },
    { href: "/stock/inventories", label: t("inventories"), show: true },
    { href: "/stock/transfers", label: t("transfers"), show: true },
  ];

  return (
    <nav className="tabs" aria-label={t("label")}>
      <Link href="/">{t("home")}</Link>
      {tabs
        .filter((tab) => tab.show)
        .map((tab) => (
          <Link key={tab.href} href={tab.href} aria-current={pathname === tab.href || (tab.href.length > 7 && pathname.startsWith(`${tab.href}/`)) ? "page" : undefined}>
            {tab.label}
          </Link>
        ))}
    </nav>
  );
}
