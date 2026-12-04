import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { TicketList } from "@/components/maintenance/TicketList";
import { resolveLocale } from "@/i18n/routing";
import type { TicketView } from "@/lib/maintenance";

const VIEWS: TicketView[] = ["open", "all", "mine", "assigned", "to_validate"];

type Props = { params: Promise<{ locale: string }>; searchParams: Promise<{ view?: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "Maintenance" });
  return { title: `${t("views.open")} – SIGLS` };
}

export default async function Page({ params, searchParams }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  const requested = (await searchParams).view as TicketView | undefined;
  const view = requested && VIEWS.includes(requested) ? requested : "open";
  return <TicketList key={view} view={view} />;
}
