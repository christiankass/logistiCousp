"use client";

import { useLocale, useTranslations } from "next-intl";
import { useEffect, useRef, useState, type ReactNode } from "react";
import { LanguageSwitcher } from "@/components/LanguageSwitcher";
import { NotificationBell } from "@/components/socle/NotificationBell";
import { Link, usePathname, useRouter } from "@/i18n/navigation";
import { loadSession, logout, type Profile } from "@/lib/auth";
import { isCurrent, menuFor } from "@/lib/menu";
import { Icon } from "./Icon";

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
        <header className="topbar bare">
          <Brand />
          <LanguageSwitcher />
        </header>
        <main className="container">{children}</main>
      </>
    );
  }

  const groups = user ? menuFor(user) : [];

  return (
    <div className={`shell${open ? " menu-open" : ""}`}>
      <aside className="sidebar" id="app-menu" aria-label={t("menu")}>
        <div className="sidebar-head">
          <Brand />
          <button type="button" className="icon-button only-mobile" onClick={() => setOpen(false)} aria-label={t("closeMenu")}>
            <Icon name="close" />
          </button>
        </div>
        <nav aria-label={t("menu")}>
          {groups.map((g) => (
            <div key={g.key} className="nav-group">
              {g.key !== "main" && <p className="nav-title">{t(`groups.${g.key}`)}</p>}
              <ul>
                {g.items.map((i) => (
                  <li key={i.key}>
                    <Link href={i.href} className="nav-link" aria-current={isCurrent(i, pathname) ? "page" : undefined}>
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
          <p className="sidebar-foot small">
            <span className="org-code">{user.organization.code}</span> {user.organization.name}
          </p>
        )}
      </aside>
      <div className="scrim" onClick={() => setOpen(false)} aria-hidden="true" />

      <div className="shell-main">
        <header className="topbar">
          <button
            type="button"
            className="icon-button menu-toggle only-mobile"
            onClick={() => setOpen(true)}
            aria-label={t("openMenu")}
            aria-controls="app-menu"
            aria-expanded={open}
          >
            <Icon name="menu" />
          </button>
          <span className="only-mobile">
            <Brand />
          </span>
          <div className="topbar-actions">
            <NotificationBell />
            <LanguageSwitcher />
            {user && <UserMenu user={user} />}
          </div>
        </header>
        <main className="container">{children}</main>
      </div>
    </div>
  );
}

function Brand() {
  const t = useTranslations("App");
  return (
    <Link href="/" className="brand">
      <span className="brand-mark" aria-hidden="true">S</span>
      <span>
        <strong>{t("name")}</strong> <span className="brand-orgs">{t("organizations")}</span>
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
    <div className="user-menu" ref={ref}>
      <button type="button" className="avatar-button" onClick={() => setOpen((o) => !o)} aria-expanded={open} aria-haspopup="true" aria-label={t("account", { name: user.full_name })}>
        <span className="avatar" aria-hidden="true">{initials(user.full_name)}</span>
        <span className="avatar-name">{user.full_name}</span>
      </button>
      {open && (
        <div className="user-panel" role="menu">
          <p className="user-name">{user.full_name}</p>
          <p className="small muted">{user.email}</p>
          {user.organization && <p className="small muted">{user.organization.code} – {user.organization.name}</p>}
          {user.roles.length > 0 && (
            <>
              <p className="nav-title">{td("rolesTitle")}</p>
              <ul className="role-list">
                {user.roles.map((r) => (
                  <li key={`${r.code}-${r.scope_type}-${r.scope_id ?? ""}`} className="small">
                    {r.name} <span className="muted">({td(`scopes.${r.scope_type}`)})</span>
                  </li>
                ))}
              </ul>
            </>
          )}
          <Link href="/password" className="menu-item" role="menuitem">
            <Icon name="key" size={18} /> {td("changePassword")}
          </Link>
          <button type="button" className="menu-item" role="menuitem" onClick={onLogout}>
            <Icon name="logout" size={18} /> {td("logout")}
          </button>
        </div>
      )}
    </div>
  );
}
