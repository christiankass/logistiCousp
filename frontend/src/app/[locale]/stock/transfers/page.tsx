import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { TransferList } from "@/components/stock/TransferList";
import { resolveLocale } from "@/i18n/routing";
import { TRANSFER_VIEWS, type TransferView } from "@/lib/stockops";

type Props = { params: Promise<{ locale: string }>; searchParams: Promise<{ view?: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "StockOps" });
  return { title: `${t("transfers.title")} – SIGLS` };
}

export default async function Page({ params, searchParams }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  const requested = (await searchParams).view as TransferView | undefined;
  const view = requested && TRANSFER_VIEWS.includes(requested) ? requested : "all";
  return <TransferList key={view} initialView={view} />;
}
