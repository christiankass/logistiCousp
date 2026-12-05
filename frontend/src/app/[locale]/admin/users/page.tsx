import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { UserAdmin } from "@/components/socle/UserAdmin";
import { resolveLocale } from "@/i18n/routing";

type Props = { params: Promise<{ locale: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "Socle" });
  return { title: `${t("users.title")} – SIGLS` };
}

export default async function Page({ params }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  return <UserAdmin />;
}
