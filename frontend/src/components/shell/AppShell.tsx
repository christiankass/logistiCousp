"use client";

import { useLocale, useTranslations } from "next-intl";
import { useEffect, useRef, useState, type ReactNode } from "react";
import { LanguageSwitcher } from "@/components/LanguageSwitcher";
import { NotificationBell } from "@/components/socle/NotificationBell";
import { Link, usePathname, useRouter } from "@/i18n/navigation";
import { loadSession, logout, type Profile } from "@/lib/auth";
import { isCurrent, menuFor } from "@/lib/menu";
import { cn } from "../ui";
import { Icon } from "./Icon";

const focusRing = "focus-visible:outline-2 focus-visible:outline-accent";
const topbar = "flex min-h-14 items-center justify-between gap-2 border-b border-line bg-surface px-3 py-2 sm:px-5 print:hidden";
const main = "mx-auto w-full max-w-6xl space-y-4 px-4 py-5 sm:px-6 lg:py-8 print:max-w-none print:p-0";
const iconButton = cn("grid size-10 cursor-pointer place-items-center rounded-lg transition-colors hover:bg-accent-soft lg:hidden", focusRing);
const groupTitle = "px-2 pb-1.5 text-xs font-semibold tracking-wider text-muted uppercase";
const menuItem = cn("flex w-full cursor-pointer items-center gap-2 border-t border-line px-1 py-2.5 text-left hover:text-accent", focusRing);

/** Pages affichées sans menu : connexion et mot de passe provisoire. */
const BARE = ["/login", "/password"];

export const initials = (name: string) =>
  name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((w) => w[0]!.toUpperCase())
    .join("");

/**
 * Cadre de l'application : menu latéral (modules actifs et autorisés),
 * en-tête avec notifications, langue et compte. Sur mobile, le menu
 * s'ouvre par le bouton ☰ et se referme après chaque navigation.
 */
export function AppShell({ children }: { children: ReactNode }) {
  const t = useTranslations("Shell");
  const pathname = usePathname();
  const [user, setUser] = useState<Profile | null>(null);
  const [open, setOpen] = useState(false);

  useEffect(() => {
    setUser(loadSession()?.user ?? null);
    setOpen(false);
  }, [pathname]);

  useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => e.key === "Escape" && setOpen(false);
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [open]);

  if (BARE.includes(pathname)) {
    return (
      <>
        <header className={topbar}>
          <Brand />
          <LanguageSwitcher />
        </header>
        <main className={main}>{children}</main>
      </>
    );
  }

  const groups = user ? menuFor(user) : [];

  return (
    <div className="min-h-screen lg:grid lg:grid-cols-[16rem_minmax(0,1fr)] print:block">
      <aside
        id="app-menu"
        aria-label={t("menu")}
        className={cn(
          "fixed inset-y-0 left-0 z-50 flex w-[min(18rem,85vw)] flex-col gap-2 overflow-y-auto border-r border-line bg-surface p-3",
          "transition-[translate,visibility] duration-200 motion-reduce:transition-none print:hidden",
          "lg:visible lg:sticky lg:top-0 lg:z-auto lg:h-screen lg:w-auto lg:translate-x-0 lg:shadow-none",
          open ? "visible translate-x-0 shadow-panel" : "invisible -translate-x-full",
        )}
      >
        <div className="flex min-h-11 items-center justify-between px-1 pb-2">
          <Brand />
          <button type="button" className={iconButton} onClick={() => setOpen(false)} aria-label={t("closeMenu")}>
            <Icon name="close" />
          </button>
        </div>
        <nav aria-label={t("menu")} className="flex-1 space-y-4">
          {groups.map((g) => (
            <div key={g.key}>
              {g.key !== "main" && <p className={groupTitle}>{t(`groups.${g.key}`)}</p>}
              <ul className="space-y-0.5">
                {g.items.map((i) => (
                  <li key={i.key}>
                    <Link
                      href={i.href}
                      aria-current={isCurrent(i, pathname) ? "page" : undefined}
                      className={cn(
                        "flex items-center gap-2.5 rounded-lg px-2.5 py-2 text-sm font-medium transition-colors hover:bg-canvas hover:text-accent",
                        "aria-[current=page]:bg-accent-soft aria-[current=page]:font-semibold aria-[current=page]:text-accent",
                        focusRing,
                      )}
                    >
                      <Icon name={i.icon} />
                      <span>{t(`items.${i.key}` as "items.home")}</span>
                    </Link>
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </nav>
        {user?.organization && (
          <p className="border-t border-line px-2 pt-3 text-sm text-muted">
            <span className="mr-1 inline-block rounded-sm bg-accent-soft px-1.5 font-semibold text-accent">{user.organization.code}</span> {user.organization.name}
          </p>
        )}
      </aside>
      {open && <div className="fixed inset-0 z-40 bg-black/45 lg:hidden" onClick={() => setOpen(false)} aria-hidden="true" />}

      <div className="flex min-w-0 flex-col">
        <header className={cn(topbar, "sticky top-0 z-20")}>
          <button
            type="button"
            className={iconButton}
            onClick={() => setOpen(true)}
            aria-label={t("openMenu")}
            aria-controls="app-menu"
            aria-expanded={open}
          >
            <Icon name="menu" />
          </button>
          <span className="lg:hidden">
            <Brand />
          </span>
          <div className="ml-auto flex items-center gap-1.5 sm:gap-3">
            <NotificationBell />
            <LanguageSwitcher />
            {user && <UserMenu user={user} />}
          </div>
        </header>
        <main className={main}>{children}</main>
      </div>
    </div>
  );
}

function Brand() {
  const t = useTranslations("App");
  return (
    <Link href="/" className={cn("inline-flex items-center gap-2 rounded-lg whitespace-nowrap", focusRing)}>
      <span className="grid size-8 place-items-center rounded-lg bg-accent font-extrabold text-white" aria-hidden="true">S</span>
      <span>
        <strong>{t("name")}</strong> <span className="text-sm text-muted max-sm:hidden">{t("organizations")}</span>
      </span>
    </Link>
  );
}

/** Menu du compte : identité, rôles, mot de passe et déconnexion. */
function UserMenu({ user }: { user: Profile }) {
  const t = useTranslations("Shell");
  const td = useTranslations("Dashboard");
  const locale = useLocale();
  const router = useRouter();
  const pathname = usePathname();
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);

  useEffect(() => setOpen(false), [pathname]);
  useEffect(() => {
    if (!open) return;
    const onClick = (e: MouseEvent) => ref.current && !ref.current.contains(e.target as Node) && setOpen(false);
    const onKey = (e: KeyboardEvent) => e.key === "Escape" && setOpen(false);
    document.addEventListener("mousedown", onClick);
    window.addEventListener("keydown", onKey);
    return () => {
      document.removeEventListener("mousedown", onClick);
      window.removeEventListener("keydown", onKey);
    };
  }, [open]);

  async function onLogout() {
    const token = loadSession()?.token;
    if (token) await logout(token, locale).catch(() => undefined);
    router.replace("/login");
  }

  return (
    <div className="relative" ref={ref}>
      <button type="button" className={cn("flex cursor-pointer items-center gap-2 rounded-full border border-line p-0.5 transition-colors hover:bg-accent-soft md:pr-3", focusRing)} onClick={() => setOpen((o) => !o)} aria-expanded={open} aria-haspopup="true" aria-label={t("account", { name: user.full_name })}>
        <span className="grid size-8 place-items-center rounded-full bg-accent text-xs font-bold text-white" aria-hidden="true">{initials(user.full_name)}</span>
        <span className="max-w-48 truncate text-sm max-md:hidden">{user.full_name}</span>
      </button>
      {open && (
        <div className="absolute top-full right-0 z-30 mt-1.5 w-72 rounded-xl border border-line bg-surface p-4 shadow-panel" role="menu">
          <p className="font-bold">{user.full_name}</p>
          <p className="text-sm text-muted">{user.email}</p>
          {user.organization && <p className="text-sm text-muted">{user.organization.code} – {user.organization.name}</p>}
          {user.roles.length > 0 && (
            <>
              <p className={cn(groupTitle, "px-0 pt-3")}>{td("rolesTitle")}</p>
              <ul className="list-disc pb-3 pl-5">
                {user.roles.map((r) => (
                  <li key={`${r.code}-${r.scope_type}-${r.scope_id ?? ""}`} className="text-sm">
                    {r.name} <span className="text-muted">({td(`scopes.${r.scope_type}`)})</span>
                  </li>
                ))}
              </ul>
            </>
          )}
          <Link href="/password" className={menuItem} role="menuitem">
            <Icon name="key" size={18} /> {td("changePassword")}
          </Link>
          <button type="button" className={menuItem} role="menuitem" onClick={onLogout}>
            <Icon name="logout" size={18} /> {td("logout")}
          </button>
        </div>
      )}
    </div>
  );
}
