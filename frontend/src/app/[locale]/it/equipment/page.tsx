import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { EquipmentList } from "@/components/it/EquipmentList";
import { resolveLocale } from "@/i18n/routing";
import { EQUIPMENT_VIEWS, type EquipmentView } from "@/lib/it";

type Props = { params: Promise<{ locale: string }>; searchParams: Promise<{ view?: string; it_type?: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "It" });
  return { title: `${t("equipment.views.all")} – SIGLS` };
}

export default async function Page({ params, searchParams }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  const search = await searchParams;
  const requested = search.view as EquipmentView | undefined;
  const view = requested && EQUIPMENT_VIEWS.includes(requested) ? requested : "all";
  return <EquipmentList key={`${view}-${search.it_type ?? ""}`} view={view} itType={search.it_type} />;
}
