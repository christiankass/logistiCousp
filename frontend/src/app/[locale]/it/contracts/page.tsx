import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { ContractList } from "@/components/it/ContractList";
import { resolveLocale } from "@/i18n/routing";
import { CONTRACT_VIEWS, type ContractView } from "@/lib/it";

type Props = { params: Promise<{ locale: string }>; searchParams: Promise<{ view?: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "It" });
  return { title: `${t("contracts.views.all")} – SIGLS` };
}

export default async function Page({ params, searchParams }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  const search = await searchParams;
  const requested = search.view as ContractView | undefined;
  const view = requested && CONTRACT_VIEWS.includes(requested) ? requested : "all";
  return <ContractList key={`${view}`} view={view} />;
}
