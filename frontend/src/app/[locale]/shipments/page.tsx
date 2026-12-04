import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { ShipmentList } from "@/components/emergency/ShipmentList";
import { resolveLocale } from "@/i18n/routing";

type Props = { params: Promise<{ locale: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "Emergency" });
  return { title: `${t("shipments.title")} – SIGLS` };
}

export default async function Page({ params }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  return <ShipmentList />;
}
