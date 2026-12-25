"use client";

import { useEffect, useRef, type ComponentProps } from "react";
import { Link } from "@/i18n/navigation";
import { cn } from "./cn";

/** Rangée d'onglets. Sur mobile, elle défile au lieu de s'empiler, et l'onglet ouvert est amené à l'écran. */
export function Tabs({ className, ...props }: ComponentProps<"nav">) {
  const ref = useRef<HTMLElement>(null);
  useEffect(() => {
    const nav = ref.current;
    const active = nav?.querySelector<HTMLElement>('[aria-current="page"]');
    if (nav && active) nav.scrollLeft = active.offsetLeft - nav.offsetLeft - (nav.clientWidth - active.offsetWidth) / 2;
  }, []);
  return <nav ref={ref} className={cn("flex gap-1 overflow-x-auto border-b border-line pb-2 md:flex-wrap print:hidden", className)} {...props} />;
}

/** Onglet ; `aria-current="page"` marque celui qui est ouvert. */
export function Tab({ className, ...props }: ComponentProps<typeof Link>) {
  return (
    <Link
      className={cn(
        "shrink-0 rounded-lg px-3 py-1.5 text-sm font-medium whitespace-nowrap text-muted transition-colors",
        "hover:bg-accent-soft hover:text-accent aria-[current=page]:bg-accent aria-[current=page]:text-white",
        "focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-accent",
        className,
      )}
      {...props}
    />
  );
}

export type NavItem = { key: string; href: string; label: string; show?: boolean };

/** Onglets d'un module ; un onglet n'apparaît que si le rôle le permet (show). */
export function ModuleNav({ label, home, items, current }: { label: string; home: string; items: NavItem[]; current: string | null }) {
  return (
    <Tabs aria-label={label}>
      <Tab href="/">{home}</Tab>
      {items
        .filter((i) => i.show !== false)
        .map((i) => (
          <Tab key={i.href} href={i.href} aria-current={current === i.key ? "page" : undefined}>
            {i.label}
          </Tab>
        ))}
    </Tabs>
  );
}
