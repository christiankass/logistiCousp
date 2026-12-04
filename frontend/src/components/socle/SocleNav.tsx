"use client";

import { useTranslations } from "next-intl";
import type { Profile } from "@/lib/auth";
import { ModuleNav } from "../common/ui";
import { hasCapability } from "../useSession";

export type SocleTab = "notifications" | "audit" | "workflows" | null;

/** Onglets du socle : notifications pour tous, audit et circuits selon les droits. */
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
      ]}
    />
  );
}
