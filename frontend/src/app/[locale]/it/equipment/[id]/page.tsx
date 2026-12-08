import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { EquipmentDetail } from "@/components/it/EquipmentDetail";
import { resolveLocale } from "@/i18n/routing";

type Props = { params: Promise<{ locale: string; id: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "It" });
  return { title: `${t("equipment.views.all")} – SIGLS` };
}

export default async function Page({ params }: Props) {
  const { locale, id } = await params;
  setRequestLocale(resolveLocale(locale));
  if (!/^\d+$/.test(id)) notFound();
  return <EquipmentDetail id={Number(id)} />;
}
