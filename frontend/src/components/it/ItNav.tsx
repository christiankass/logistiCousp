"use client";

import { useTranslations } from "next-intl";
import type { Profile } from "@/lib/auth";
import type { Criticality, Expiry } from "@/lib/it";
import { Badge, ModuleNav, type Tone } from "../ui";
import { hasCapability } from "../useSession";

export type ItTab = "overview" | "equipment" | "licenses" | "contracts" | "mine" | "new" | null;

/** Onglets du module Parc informatique ; un agent sans droit de lecture ne voit que « Mon matériel ». */
export function ItNav({ user, current }: { user: Profile; current: ItTab }) {
  const t = useTranslations("It.nav");
  const read = hasCapability(user, "it.read");
  return (
    <ModuleNav
      label={t("label")}
      home={t("home")}
      current={current}
      items={[
        { key: "overview", href: "/it", label: t("overview"), show: read },
        { key: "equipment", href: "/it/equipment", label: t("equipment"), show: read },
        { key: "licenses", href: "/it/licenses", label: t("licenses"), show: read },
        { key: "contracts", href: "/it/contracts", label: t("contracts"), show: read },
        { key: "mine", href: "/it/mine", label: t("mine") },
        { key: "new", href: "/it/equipment/new", label: t("new"), show: hasCapability(user, "it.manage") },
      ]}
    />
  );
}

/** Échéance d'une licence, d'un contrat ou d'une garantie. */
export function ExpiryBadge({ expiry }: { expiry: Expiry }) {
  const t = useTranslations("It.expiry");
  if (expiry === null) return <Badge>{t("none")}</Badge>;
  return <Badge tone={expiry === "expired" ? "danger" : expiry === "soon" ? "warn" : "ok"}>{t(expiry)}</Badge>;
}

const criticalityTone: Record<Criticality, Tone | undefined> = { BASSE: undefined, NORMALE: undefined, HAUTE: "warn", CRITIQUE: "danger" };

export function CriticalityBadge({ value }: { value: Criticality }) {
  const t = useTranslations("It.criticality");
  return <Badge tone={criticalityTone[value]}>{t(value)}</Badge>;
}
