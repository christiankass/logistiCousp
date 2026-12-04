import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { TicketForm } from "@/components/maintenance/TicketForm";
import { resolveLocale } from "@/i18n/routing";

type Props = { params: Promise<{ locale: string }>; searchParams: Promise<{ asset?: string; vehicle?: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "Maintenance" });
  return { title: `${t("form.title")} – SIGLS` };
}

export default async function Page({ params, searchParams }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  const { asset, vehicle } = await searchParams;
  const id = (v?: string) => (v && /^\d+$/.test(v) ? Number(v) : undefined);
  return <TicketForm assetId={id(asset)} vehicleId={id(vehicle)} />;
}
