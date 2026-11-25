import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { RequestForm } from "@/components/requests/RequestForm";
import { resolveLocale } from "@/i18n/routing";

type Props = { params: Promise<{ locale: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "Requests" });
  return { title: `${t("form.newTitle")} – SIGLS` };
}

export default async function Page({ params }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  return <RequestForm />;
}
