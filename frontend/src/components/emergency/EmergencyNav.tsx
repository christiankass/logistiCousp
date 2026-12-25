"use client";

import { useTranslations } from "next-intl";
import type { Profile } from "@/lib/auth";
import type { OperationStatus, ShipmentStatus } from "@/lib/emergency";
import { Badge, ModuleNav, type Tone } from "../ui";
import { hasCapability } from "../useSession";

export type EmergencyTab = "operations" | "shipments" | "new" | null;

/** Onglets du module Urgences. */
export function EmergencyNav({ user, current }: { user: Profile; current: EmergencyTab }) {
  const t = useTranslations("Emergency.nav");
  return (
    <ModuleNav
      label={t("label")}
      home={t("home")}
      current={current}
      items={[
        { key: "operations", href: "/emergencies", label: t("operations") },
        { key: "shipments", href: "/shipments", label: t("shipments") },
        { key: "new", href: "/emergencies/new", label: t("new"), show: hasCapability(user, "emergency.manage") },
      ]}
    />
  );
}

const operationTone: Partial<Record<OperationStatus, Tone>> = { ACTIVE: "danger", PREPARATION: "warn", DESESCALADE: "warn", CLOTUREE: "ok" };
const shipmentTone: Partial<Record<ShipmentStatus, Tone>> = { EN_TRANSIT: "warn", LIVREE: "ok", LIVREE_AVEC_ECART: "warn", PERDUE: "danger" };

export function OperationBadge({ status }: { status: OperationStatus }) {
  const t = useTranslations("Emergency.status");
  return <Badge tone={operationTone[status]}>{t(status)}</Badge>;
}

export function ShipmentBadge({ status }: { status: ShipmentStatus }) {
  const t = useTranslations("Emergency.shipmentStatus");
  return <Badge tone={shipmentTone[status]}>{t(status)}</Badge>;
}
