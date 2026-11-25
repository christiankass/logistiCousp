import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { RequestList } from "@/components/requests/RequestList";
import { resolveLocale } from "@/i18n/routing";
import type { RequestView } from "@/lib/requests";

type Props = { params: Promise<{ locale: string }>; searchParams: Promise<{ view?: string }> };

const VIEWS: RequestView[] = ["all", "mine", "to_approve", "to_execute"];

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "Requests" });
  return { title: `${t("list.title")} – SIGLS` };
}

export default async function Page({ params, searchParams }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  const requested = (await searchParams).view as RequestView | undefined;
  const view = requested && VIEWS.includes(requested) ? requested : "all";
  return <RequestList key={view} view={view} />;
}
