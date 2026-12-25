import type { ComponentProps, ReactNode } from "react";
import { cn } from "./cn";

/** Fiche : couples libellé / valeur en colonnes. */
export function Facts({ className, ...props }: ComponentProps<"dl">) {
  return <dl className={cn("grid grid-cols-2 gap-x-4 gap-y-3 sm:grid-cols-[repeat(auto-fit,minmax(12rem,1fr))]", className)} {...props} />;
}

export function Fact({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="min-w-0 wrap-break-word">
      <dt className="text-sm text-muted">{label}</dt>
      <dd className="mt-0.5">{children}</dd>
    </div>
  );
}
