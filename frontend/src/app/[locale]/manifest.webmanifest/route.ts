import { getTranslations } from "next-intl/server";
import { resolveLocale, routing } from "@/i18n/routing";

// Manifeste PWA dans la langue de l'utilisateur (installation sur smartphone).
export function generateStaticParams() {
  return routing.locales.map((locale) => ({ locale }));
}

export async function GET(_req: Request, { params }: { params: Promise<{ locale: string }> }) {
  const locale = resolveLocale((await params).locale);
  const t = await getTranslations({ locale, namespace: "Metadata" });

  return Response.json(
    {
      name: t("title"),
      short_name: "SIGLS",
      description: t("description"),
      lang: locale,
      start_url: `/${locale}`,
      scope: "/",
      display: "standalone",
      background_color: "#ffffff",
      theme_color: "#0b5c4a",
      icons: [
        { src: "/icons/icon.svg", sizes: "any", type: "image/svg+xml", purpose: "any" },
        { src: "/icons/icon-maskable.svg", sizes: "any", type: "image/svg+xml", purpose: "maskable" },
      ],
    },
    { headers: { "Content-Type": "application/manifest+json" } },
  );
}
