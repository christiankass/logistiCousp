import { setRequestLocale } from "next-intl/server";
import { Dashboard } from "@/components/Dashboard";
import { resolveLocale } from "@/i18n/routing";

type Props = { params: Promise<{ locale: string }> };

export default async function HomePage({ params }: Props) {
  setRequestLocale(resolveLocale((await params).locale));
  return <Dashboard />;
}
