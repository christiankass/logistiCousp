"use client";

import { useTranslations } from "next-intl";
import { Link } from "@/i18n/navigation";
import type { Profile } from "@/lib/auth";
import type { RequestView } from "@/lib/requests";
import { hasCapability } from "../useSession";

export type RequestTab = RequestView | "new" | null;

/** Onglets du module Demandes ; chacun n'apparaît que si le rôle le permet. */
export function RequestNav({ user, current }: { user: Profile; current: RequestTab }) {
  const t = useTranslations("Requests.nav");
  const tabs: { key: RequestTab; href: string; label: string; show: boolean }[] = [
    { key: "all", href: "/requests", label: t("all"), show: true },
    { key: "mine", href: "/requests?view=mine", label: t("mine"), show: hasCapability(user, "request.create") },
    { key: "to_approve", href: "/requests?view=to_approve", label: t("to_approve"), show: hasCapability(user, "request.approve") },
    { key: "to_execute", href: "/requests?view=to_execute", label: t("to_execute"), show: hasCapability(user, "request.execute") },
    { key: "new", href: "/requests/new", label: t("new"), show: hasCapability(user, "request.create") },
  ];

  return (
    <nav className="tabs" aria-label={t("label")}>
      <Link href="/">{t("home")}</Link>
      {tabs
        .filter((tab) => tab.show)
        .map((tab) => (
          <Link key={tab.href} href={tab.href} aria-current={current === tab.key ? "page" : undefined}>
            {tab.label}
          </Link>
        ))}
    </nav>
  );
}
