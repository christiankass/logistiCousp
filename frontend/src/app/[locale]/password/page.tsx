import type { Metadata } from "next";
import { getTranslations, setRequestLocale } from "next-intl/server";
import { ChangePasswordForm } from "@/components/ChangePasswordForm";
import { resolveLocale } from "@/i18n/routing";

type Props = { params: Promise<{ locale: string }> };

export async function generateMetadata({ params }: Props): Promise<Metadata> {
  const t = await getTranslations({ locale: resolveLocale((await params).locale), namespace: "Password" });
  return { title: t("pageTitle") };
}

export default async function PasswordPage({ params }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  return <ChangePasswordForm />;
}
