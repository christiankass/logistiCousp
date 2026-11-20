import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { MovementList } from "@/components/stock/MovementList";
import { resolveLocale } from "@/i18n/routing";

type Props = { params: Promise<{ locale: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "Stock" });
  return { title: `${t("movements.title")} – SIGLS` };
}

export default async function Page({ params }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  return <MovementList />;
}
