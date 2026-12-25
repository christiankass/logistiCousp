"use client";

import { useTranslations } from "next-intl";
import type { Profile } from "@/lib/auth";
import { Badge, ModuleNav, type Tone } from "../ui";
import { hasCapability } from "../useSession";
import type { AssetStatus } from "@/lib/assets";

export type AssetTab = "all" | "assigned" | "down" | "disposals" | "new" | null;

/** Onglets du module Patrimoine. */
export function AssetNav({ user, current }: { user: Profile; current: AssetTab }) {
  const t = useTranslations("Assets.nav");
  return (
    <ModuleNav
      label={t("label")}
      home={t("home")}
      current={current}
      items={[
        { key: "all", href: "/assets", label: t("all") },
        { key: "assigned", href: "/assets?view=assigned", label: t("assigned") },
        { key: "down", href: "/assets?view=down", label: t("down") },
        { key: "disposals", href: "/assets?view=disposals", label: t("disposals"), show: hasCapability(user, "asset.dispose.approve") || hasCapability(user, "asset.dispose") },
        { key: "new", href: "/assets/new", label: t("new"), show: hasCapability(user, "asset.manage") },
      ]}
    />
  );
}

const tone: Partial<Record<AssetStatus, Tone>> = { DISPONIBLE: "ok", AFFECTE: "ok", EN_PANNE: "danger", EN_REPARATION: "warn", REFORME: "danger" };

export function AssetBadge({ status }: { status: AssetStatus }) {
  const t = useTranslations("Assets.status");
  return <Badge tone={tone[status]}>{t(status)}</Badge>;
}
