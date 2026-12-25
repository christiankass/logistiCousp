"use client";

import { useTranslations } from "next-intl";
import type { PurchaseOrderStatus, PurchaseRequestStatus } from "@/lib/procurement";
import { Badge, type Tone } from "../ui";

const requestTone: Partial<Record<PurchaseRequestStatus, Tone>> = {
  REJETEE: "danger", ANNULEE: "danger", EN_VALIDATION: "warn", SOUMISE: "warn", EN_CONSULTATION: "warn", APPROUVEE: "ok", COMMANDEE: "ok",
};
const orderTone: Partial<Record<PurchaseOrderStatus, Tone>> = {
  ANNULE: "danger", A_VALIDER: "warn", PARTIELLEMENT_RECU: "warn", VALIDE: "ok", ENVOYE: "ok", RECU: "ok", CLOTURE: "ok",
};

/** Statut d'une demande d'achat, traduit. */
export function PurchaseRequestBadge({ status }: { status: PurchaseRequestStatus }) {
  const t = useTranslations("Procurement.requestStatus");
  return <Badge tone={requestTone[status]}>{t(status)}</Badge>;
}

/** Statut d'un bon de commande, traduit. */
export function PurchaseOrderBadge({ status }: { status: PurchaseOrderStatus }) {
  const t = useTranslations("Procurement.orderStatus");
  return <Badge tone={orderTone[status]}>{t(status)}</Badge>;
}
