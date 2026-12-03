import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { MissionList } from "@/components/fleet/MissionList";
import { resolveLocale } from "@/i18n/routing";
import type { MissionView } from "@/lib/fleet";

const VIEWS: MissionView[] = ["all", "to_plan", "mine", "driving", "in_progress"];

type Props = { params: Promise<{ locale: string }>; searchParams: Promise<{ view?: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "Fleet" });
  return { title: `${t("views.all")} – SIGLS` };
}

export default async function Page({ params, searchParams }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  const requested = (await searchParams).view as MissionView | undefined;
  const view = requested && VIEWS.includes(requested) ? requested : "all";
  return <MissionList key={view} view={view} />;
}
