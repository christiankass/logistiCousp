import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { LicenseList } from "@/components/it/LicenseList";
import { resolveLocale } from "@/i18n/routing";
import { LICENSE_VIEWS, type LicenseView } from "@/lib/it";

type Props = { params: Promise<{ locale: string }>; searchParams: Promise<{ view?: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "It" });
  return { title: `${t("licenses.views.all")} – SIGLS` };
}

export default async function Page({ params, searchParams }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  const search = await searchParams;
  const requested = search.view as LicenseView | undefined;
  const view = requested && LICENSE_VIEWS.includes(requested) ? requested : "all";
  return <LicenseList key={`${view}`} view={view} />;
}
