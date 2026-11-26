"use client";

import { useTranslations } from "next-intl";
import { Link } from "@/i18n/navigation";
import type { Profile } from "@/lib/auth";
import { hasCapability } from "../useSession";

export type ProcurementTab = "requests" | "drafts" | "to_approve" | "to_order" | "orders" | "to_validate" | "to_receive" | "suppliers" | "new" | null;

/** Onglets du module Approvisionnement ; chacun n'apparaît que si le rôle le permet. */
export function ProcurementNav({ user, current }: { user: Profile; current: ProcurementTab }) {
  const t = useTranslations("Procurement.nav");
  const buyer = hasCapability(user, "purchase.create");
  const tabs: { key: ProcurementTab; href: string; show: boolean }[] = [
    { key: "requests", href: "/procurement", show: true },
    { key: "drafts", href: "/procurement?view=drafts", show: buyer },
    { key: "to_approve", href: "/procurement?view=to_approve", show: hasCapability(user, "purchase.approve") },
    { key: "to_order", href: "/procurement?view=to_order", show: buyer },
    { key: "orders", href: "/procurement/orders", show: true },
    { key: "to_validate", href: "/procurement/orders?view=to_validate", show: hasCapability(user, "purchase.validate") },
    { key: "to_receive", href: "/procurement/orders?view=to_receive", show: hasCapability(user, "purchase.receive") },
    { key: "suppliers", href: "/procurement/suppliers", show: true },
    { key: "new", href: "/procurement/new", show: buyer },
  ];

  return (
    <nav className="tabs" aria-label={t("label")}>
      <Link href="/">{t("home")}</Link>
      {tabs
        .filter((tab) => tab.show)
        .map((tab) => (
          <Link key={tab.href} href={tab.href} aria-current={current === tab.key ? "page" : undefined}>
            {t(tab.key as Exclude<ProcurementTab, null>)}
          </Link>
        ))}
    </nav>
  );
}
