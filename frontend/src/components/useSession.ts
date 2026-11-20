"use client";

import { useLocale } from "next-intl";
import { useEffect, useState } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError, clearSession, fetchMe, loadSession, type Profile } from "@/lib/auth";

export type SessionContext = { token: string; locale: string; user: Profile };

/**
 * Session de la page : sans session valide, renvoie vers /login. Le profil
 * est rafraîchi dans la langue affichée ; un jeton refusé déconnecte.
 */
export function useSession(): SessionContext | null {
  const locale = useLocale();
  const router = useRouter();
  const [ctx, setCtx] = useState<SessionContext | null>(null);

  useEffect(() => {
    const session = loadSession();
    if (!session) {
      router.replace("/login");
      return;
    }
    setCtx({ token: session.token, locale, user: session.user });
    fetchMe(session.token, locale)
      .then((user) => setCtx({ token: session.token, locale, user }))
      .catch((e) => {
        if (e instanceof ApiError && e.status === 401) {
          clearSession();
          router.replace("/login");
        }
      });
  }, [locale, router]);

  return ctx;
}

export function hasCapability(user: Profile, capability: string): boolean {
  return (user.capabilities ?? []).includes(capability);
}
