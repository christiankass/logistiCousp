import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { RequestDetail } from "@/components/requests/RequestDetail";
import { resolveLocale } from "@/i18n/routing";

type Props = { params: Promise<{ locale: string; id: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "Requests" });
  return { title: `${t("list.title")} – SIGLS` };
}

export default async function Page({ params }: Props) {
  const { locale, id } = await params;
  setRequestLocale(resolveLocale(locale));
  if (!/^\d+$/.test(id)) notFound();
  return <RequestDetail id={Number(id)} />;
}
