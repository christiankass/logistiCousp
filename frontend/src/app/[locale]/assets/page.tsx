import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { AssetList } from "@/components/assets/AssetList";
import { resolveLocale } from "@/i18n/routing";
import type { AssetView } from "@/lib/assets";

const VIEWS: AssetView[] = ["all", "assigned", "down", "disposals"];

type Props = { params: Promise<{ locale: string }>; searchParams: Promise<{ view?: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "Assets" });
  return { title: `${t("views.all")} – SIGLS` };
}

export default async function Page({ params, searchParams }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  const requested = (await searchParams).view as AssetView | undefined;
  const view = requested && VIEWS.includes(requested) ? requested : "all";
  return <AssetList key={view} view={view} />;
}
