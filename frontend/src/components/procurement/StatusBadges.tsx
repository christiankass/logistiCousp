"use client";

import { useTranslations } from "next-intl";
import type { PurchaseOrderStatus, PurchaseRequestStatus } from "@/lib/procurement";

const requestTone: Partial<Record<PurchaseRequestStatus, string>> = {
  REJETEE: "danger", ANNULEE: "danger", EN_VALIDATION: "warn", SOUMISE: "warn", EN_CONSULTATION: "warn", APPROUVEE: "ok", COMMANDEE: "ok",
};
const orderTone: Partial<Record<PurchaseOrderStatus, string>> = {
  ANNULE: "danger", A_VALIDER: "warn", PARTIELLEMENT_RECU: "warn", VALIDE: "ok", ENVOYE: "ok", RECU: "ok", CLOTURE: "ok",
};

/** Statut d'une demande d'achat, traduit. */
export function PurchaseRequestBadge({ status }: { status: PurchaseRequestStatus }) {
  const t = useTranslations("Procurement.requestStatus");
  return <span className={`badge ${requestTone[status] ?? ""}`.trim()}>{t(status)}</span>;
}

/** Statut d'un bon de commande, traduit. */
export function PurchaseOrderBadge({ status }: { status: PurchaseOrderStatus }) {
  const t = useTranslations("Procurement.orderStatus");
  return <span className={`badge ${orderTone[status] ?? ""}`.trim()}>{t(status)}</span>;
}
