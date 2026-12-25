"use client";

import { useLocale, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link, usePathname } from "@/i18n/navigation";
import { loadSession } from "@/lib/auth";
import { notificationApi } from "@/lib/socle";

export const NOTIFICATIONS_CHANGED = "sigls:notifications";

/** Cloche de l'en-tête : nombre de notifications non lues, rafraîchi chaque minute. */
export function NotificationBell() {
  const t = useTranslations("Socle.bell");
  const locale = useLocale();
  const pathname = usePathname();
  const [count, setCount] = useState<number | null>(null);

  useEffect(() => {
    const session = loadSession();
    if (!session) {
      setCount(null);
      return;
    }
    const ctx = { token: session.token, locale };
    const refresh = () => notificationApi.count(ctx).then(setCount).catch(() => undefined);
    void refresh();
    const timer = window.setInterval(refresh, 60_000);
    const onChange = (e: Event) => setCount((e as CustomEvent<number>).detail);
    window.addEventListener(NOTIFICATIONS_CHANGED, onChange);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener(NOTIFICATIONS_CHANGED, onChange);
    };
  }, [locale, pathname]);

  if (count === null) return null;
  return (
    <Link href="/notifications" className="relative inline-flex size-10 items-center justify-center rounded-full text-accent transition-colors hover:bg-accent-soft focus-visible:outline-2 focus-visible:outline-accent" aria-label={t("label", { count })} title={t("label", { count })}>
      <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
        <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9" />
        <path d="M10.3 21a1.94 1.94 0 0 0 3.4 0" />
      </svg>
      {count > 0 && <span className="absolute top-0 right-0 min-w-4.5 rounded-full bg-danger px-1 text-center text-[0.6875rem] leading-4.5 font-bold text-white">{count > 99 ? "99+" : count}</span>}
    </Link>
  );
}
