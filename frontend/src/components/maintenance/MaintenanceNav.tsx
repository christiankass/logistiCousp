"use client";

import { useTranslations } from "next-intl";
import type { Profile } from "@/lib/auth";
import type { Priority, TicketStatus } from "@/lib/maintenance";
import { Badge, ModuleNav } from "../common/ui";
import { hasCapability } from "../useSession";

export type MaintenanceTab = "all" | "open" | "mine" | "assigned" | "to_validate" | "plans" | "new" | null;

/** Onglets du module Maintenance. */
export function MaintenanceNav({ user, current }: { user: Profile; current: MaintenanceTab }) {
  const t = useTranslations("Maintenance.nav");
  const technician = user.roles.some((r) => r.code === "TECHNICIEN") || hasCapability(user, "maintenance.work");
  const manager = hasCapability(user, "maintenance.manage");
  return (
    <ModuleNav
      label={t("label")}
      home={t("home")}
      current={current}
      items={[
        { key: "open", href: "/maintenance", label: t("open") },
        { key: "assigned", href: "/maintenance?view=assigned", label: t("assigned"), show: technician },
        { key: "to_validate", href: "/maintenance?view=to_validate", label: t("to_validate"), show: manager },
        { key: "mine", href: "/maintenance?view=mine", label: t("mine") },
        { key: "all", href: "/maintenance?view=all", label: t("all") },
        { key: "plans", href: "/maintenance/plans", label: t("plans") },
        { key: "new", href: "/maintenance/new", label: t("new"), show: hasCapability(user, "maintenance.report") },
      ]}
    />
  );
}

const statusTone: Partial<Record<TicketStatus, string>> = {
  OUVERT: "danger", AFFECTE: "warn", EN_COURS: "warn", EN_ATTENTE_PIECES: "warn", RESOLU: "ok", VALIDE: "ok", ANNULE: "muted",
};
const priorityTone: Partial<Record<Priority, string>> = { CRITIQUE: "danger", HAUTE: "warn" };

export function TicketBadge({ status }: { status: TicketStatus }) {
  const t = useTranslations("Maintenance.status");
  return <Badge tone={statusTone[status]}>{t(status)}</Badge>;
}

export function PriorityBadge({ priority }: { priority: Priority }) {
  const t = useTranslations("Maintenance.priority");
  return <Badge tone={priorityTone[priority]}>{t(priority)}</Badge>;
}
