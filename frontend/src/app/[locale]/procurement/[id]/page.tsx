import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { PurchaseRequestDetail } from "@/components/procurement/PurchaseRequestDetail";
import { resolveLocale } from "@/i18n/routing";

type Props = { params: Promise<{ locale: string; id: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "Procurement" });
  return { title: `${t("requestViews.all")} – SIGLS` };
}

export default async function Page({ params }: Props) {
  const { locale, id } = await params;
  setRequestLocale(resolveLocale(locale));
  if (!/^\d+$/.test(id)) notFound();
  return <PurchaseRequestDetail id={Number(id)} />;
}
