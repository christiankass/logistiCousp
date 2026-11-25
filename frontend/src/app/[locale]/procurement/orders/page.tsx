import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { PurchaseOrderList } from "@/components/procurement/PurchaseOrderList";
import { resolveLocale } from "@/i18n/routing";
import type { PurchaseOrderView } from "@/lib/procurement";

const VIEWS: PurchaseOrderView[] = ["all", "to_validate", "to_receive"];

type Props = { params: Promise<{ locale: string }>; searchParams: Promise<{ view?: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "Procurement" });
  return { title: `${t("orderViews.all")} – SIGLS` };
}

export default async function Page({ params, searchParams }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  const requested = (await searchParams).view as PurchaseOrderView | undefined;
  const view = requested && VIEWS.includes(requested) ? requested : "all";
  return <PurchaseOrderList key={view} view={view} />;
}
