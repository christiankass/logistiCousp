"use client";

import { useTranslations } from "next-intl";
import type { Profile } from "@/lib/auth";
import type { MissionStatus, VehicleStatus } from "@/lib/fleet";
import { Badge, ModuleNav, type Tone } from "../ui";
import { hasCapability } from "../useSession";

export type FleetTab = "all" | "to_plan" | "mine" | "driving" | "in_progress" | "vehicles" | "drivers" | "new" | null;

/** Onglets du module Parc automobile. */
export function FleetNav({ user, current }: { user: Profile; current: FleetTab }) {
  const t = useTranslations("Fleet.nav");
  const driver = user.roles.some((r) => r.code === "CHAUFFEUR");
  return (
    <ModuleNav
      label={t("label")}
      home={t("home")}
      current={current}
      items={[
        { key: "all", href: "/fleet", label: t("all") },
        { key: "to_plan", href: "/fleet?view=to_plan", label: t("to_plan"), show: hasCapability(user, "mission.plan") },
        { key: "mine", href: "/fleet?view=mine", label: t("mine"), show: hasCapability(user, "mission.request") },
        { key: "driving", href: "/fleet?view=driving", label: t("driving"), show: driver },
        { key: "vehicles", href: "/fleet/vehicles", label: t("vehicles") },
        { key: "drivers", href: "/fleet/drivers", label: t("drivers") },
        { key: "new", href: "/fleet/missions/new", label: t("new"), show: hasCapability(user, "mission.request") },
      ]}
    />
  );
}

const missionTone: Partial<Record<MissionStatus, Tone>> = { DEMANDEE: "warn", PLANIFIEE: "ok", EN_COURS: "warn", TERMINEE: "ok", CLOTUREE: "ok", REJETEE: "danger", ANNULEE: "danger" };
const vehicleTone: Partial<Record<VehicleStatus, Tone>> = { DISPONIBLE: "ok", EN_MISSION: "warn", EN_MAINTENANCE: "warn", IMMOBILISE: "danger", REFORME: "danger" };

export function MissionBadge({ status }: { status: MissionStatus }) {
  const t = useTranslations("Fleet.missionStatus");
  return <Badge tone={missionTone[status]}>{t(status)}</Badge>;
}

export function VehicleBadge({ status }: { status: VehicleStatus }) {
  const t = useTranslations("Fleet.vehicleStatus");
  return <Badge tone={vehicleTone[status]}>{t(status)}</Badge>;
}
