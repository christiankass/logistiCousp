import type { ComponentProps, ElementType, ReactNode } from "react";
import { cn } from "./cn";

/** Surface blanche des cartes, partagée avec FormGrid et Table. */
export const surface = "rounded-xl border border-line bg-surface shadow-card";

type CardProps<T extends ElementType> = { as?: T } & Omit<ComponentProps<T>, "as">;

/** Carte. `as` choisit la balise (section par défaut). */
export function Card<T extends ElementType = "section">({ as, className, ...props }: CardProps<T>) {
  const Tag: ElementType = as ?? "section";
  return <Tag className={cn(surface, "min-w-0 space-y-3 p-4 sm:p-5 print:break-inside-avoid print:shadow-none", className)} {...props} />;
}

/** Carte repliable : seul le titre est visible au départ. */
export function Disclosure({ title, children }: { title: ReactNode; children: ReactNode }) {
  return (
    <Card as="details" className="not-open:space-y-0">
      <summary className="cursor-pointer rounded-sm font-medium text-accent focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent">
        {title}
      </summary>
      {children}
    </Card>
  );
}

/** Grille de cartes : autant de colonnes que la largeur le permet. `dense` pour les indicateurs. */
export function CardGrid({ dense = false, className, ...props }: ComponentProps<"div"> & { dense?: boolean }) {
  return (
    <div
      className={cn(
        "grid gap-4",
        dense ? "grid-cols-[repeat(auto-fit,minmax(min(11rem,100%),1fr))]" : "grid-cols-[repeat(auto-fit,minmax(min(18rem,100%),1fr))]",
        className,
      )}
      {...props}
    />
  );
}

/** Carte d'un chiffre clé : libellé, valeur, puis précisions éventuelles. */
export function StatCard({ label, value, tone, children }: { label: string; value: ReactNode; tone?: "danger" | "muted"; children?: ReactNode }) {
  return (
    <Card aria-label={label} className="space-y-1">
      <p className="text-sm text-muted">{label}</p>
      <p className={cn("text-2xl font-bold tabular-nums", tone === "danger" && "text-danger", tone === "muted" && "text-lg font-semibold text-muted")}>
        {value}
      </p>
      {children}
    </Card>
  );
}
