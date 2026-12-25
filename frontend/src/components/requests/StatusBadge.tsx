"use client";

import { useTranslations } from "next-intl";
import type { RequestStatus } from "@/lib/requests";
import { Badge, type Tone } from "../ui";

const tone: Partial<Record<RequestStatus, Tone>> = {
  REJETEE: "danger",
  ANNULEE: "danger",
  EN_VALIDATION: "warn",
  SOUMISE: "warn",
  PARTIELLEMENT_SERVIE: "warn",
  APPROUVEE: "ok",
  CLOTUREE: "ok",
};

/** Statut d'une demande, traduit (le code reste stable côté API). */
export function StatusBadge({ status }: { status: RequestStatus }) {
  const t = useTranslations("Requests.status");
  return <Badge tone={tone[status]}>{t(status)}</Badge>;
}
