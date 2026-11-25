import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { PurchaseRequestList } from "@/components/procurement/PurchaseRequestList";
import { resolveLocale } from "@/i18n/routing";
import type { PurchaseRequestView } from "@/lib/procurement";

const VIEWS: PurchaseRequestView[] = ["all", "drafts", "to_approve", "to_order"];

type Props = { params: Promise<{ locale: string }>; searchParams: Promise<{ view?: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "Procurement" });
  return { title: `${t("requestViews.all")} – SIGLS` };
}

export default async function Page({ params, searchParams }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  const requested = (await searchParams).view as PurchaseRequestView | undefined;
  const view = requested && VIEWS.includes(requested) ? requested : "all";
  return <PurchaseRequestList key={view} view={view} />;
}
