"use client";

import type { ReactNode } from "react";
import { Link } from "@/i18n/navigation";

/** Couple libellé / valeur d'une fiche (liste de définitions .facts). */
export function Fact({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div>
      <dt className="muted small">{label}</dt>
      <dd>{children}</dd>
    </div>
  );
}

/** Message de réussite et message d'erreur d'une page. */
export function Alerts({ notice, error }: { notice?: string | null; error?: string | null }) {
  return (
    <>
      {notice && (
        <p className="form-ok" role="status">
          {notice}
        </p>
      )}
      {error && (
        <p role="alert" className="form-error">
          {error}
        </p>
      )}
    </>
  );
}

export type NavItem = { key: string; href: string; label: string; show?: boolean };

/** Onglets d'un module ; un onglet n'apparaît que si le rôle le permet (show). */
export function ModuleNav({ label, home, items, current }: { label: string; home: string; items: NavItem[]; current: string | null }) {
  return (
    <nav className="tabs" aria-label={label}>
      <Link href="/">{home}</Link>
      {items
        .filter((i) => i.show !== false)
        .map((i) => (
          <Link key={i.href} href={i.href} aria-current={current === i.key ? "page" : undefined}>
            {i.label}
          </Link>
        ))}
    </nav>
  );
}

/** Pastille de statut traduite ; tone = ok, warn ou danger. */
export function Badge({ tone, children }: { tone?: string; children: ReactNode }) {
  return <span className={`badge ${tone ?? ""}`.trim()}>{children}</span>;
}

/** Date (AAAA-MM-JJ) ou horodatage ISO vers un objet Date affichable. */
export function toDate(v: string): Date {
  return new Date(v.length === 10 ? `${v}T00:00:00` : v);
}
