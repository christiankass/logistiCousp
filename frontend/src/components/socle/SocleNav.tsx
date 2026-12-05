"use client";

import { useTranslations } from "next-intl";
import type { Profile } from "@/lib/auth";
import { ModuleNav } from "../common/ui";
import { hasCapability } from "../useSession";

export type SocleTab = "notifications" | "audit" | "workflows" | "users" | "modules" | null;

/** Onglets du socle : notifications pour tous, audit, circuits, comptes et modules selon les droits. */
export function SocleNav({ user, current }: { user: Profile; current: SocleTab }) {
  const t = useTranslations("Socle.nav");
  return (
    <ModuleNav
      label={t("label")}
      home={t("home")}
      current={current}
      items={[
        { key: "notifications", href: "/notifications", label: t("notifications") },
        { key: "audit", href: "/admin/audit", label: t("audit"), show: hasCapability(user, "audit.read") },
        { key: "workflows", href: "/admin/workflows", label: t("workflows"), show: hasCapability(user, "workflow.manage") },
        { key: "users", href: "/admin/users", label: t("users"), show: hasCapability(user, "user.manage") },
        { key: "modules", href: "/admin/modules", label: t("modules"), show: hasCapability(user, "platform.admin") },
      ]}
    />
  );
}
