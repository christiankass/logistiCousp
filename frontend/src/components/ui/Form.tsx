import type { ComponentProps, ElementType } from "react";
import { surface } from "./Card";
import { cn } from "./cn";

type Polymorphic<T extends ElementType> = { as?: T } & Omit<ComponentProps<T>, "as">;

const control =
  "w-full min-w-0 rounded-lg border border-line bg-canvas px-3 py-2 font-normal text-ink transition-colors " +
  "placeholder:text-muted hover:border-accent/40 focus:border-accent focus:outline-2 focus:outline-accent/25 " +
  "disabled:cursor-not-allowed disabled:opacity-60";

/** Grille de champs ; une colonne sur mobile, plusieurs ensuite. `card` l'encadre. */
export function FormGrid<T extends ElementType = "form">({ as, card = false, className, ...props }: Polymorphic<T> & { card?: boolean }) {
  const Tag: ElementType = as ?? "form";
  return (
    <Tag
      className={cn(
        "grid grid-cols-[repeat(auto-fit,minmax(min(14rem,100%),1fr))] items-start gap-4 [&>button]:self-end [&>button]:justify-self-start",
        card && cn(surface, "p-4 sm:p-5"),
        className,
      )}
      {...props}
    />
  );
}

/** Barre de filtres au-dessus d'une liste ; champs en pleine largeur sur mobile. */
export function FilterBar<T extends ElementType = "div">({ as, className, ...props }: Polymorphic<T>) {
  const Tag: ElementType = as ?? "div";
  return <Tag className={cn("flex flex-wrap items-end gap-3 *:max-sm:grow", className)} {...props} />;
}

/** Libellé et champ associé. */
export function Field({ className, ...props }: ComponentProps<"label">) {
  return <label className={cn("grid min-w-0 content-start gap-1 text-sm font-medium", className)} {...props} />;
}

/** Case à cocher ou bouton radio suivi de son libellé. */
export function CheckField({ className, ...props }: ComponentProps<"label">) {
  return <label className={cn("flex items-center gap-2 text-sm", className)} {...props} />;
}

export function Input({ className, ...props }: ComponentProps<"input">) {
  return <input className={cn(control, className)} {...props} />;
}

export function Select({ className, ...props }: ComponentProps<"select">) {
  return <select className={cn(control, className)} {...props} />;
}

export function Textarea({ className, ...props }: ComponentProps<"textarea">) {
  return <textarea className={cn(control, className)} {...props} />;
}

export function Checkbox({ type = "checkbox", className, ...props }: Omit<ComponentProps<"input">, "type"> & { type?: "checkbox" | "radio" }) {
  return (
    <input
      type={type}
      className={cn("size-4.5 shrink-0 accent-accent focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent", className)}
      {...props}
    />
  );
}

const fieldsetLayouts = {
  stack: "space-y-3",
  checks: "flex flex-wrap gap-4",
  line: "flex flex-wrap items-end gap-3",
};

/** Groupe de champs : empilés, cases à cocher côte à côte, ou ligne de saisie. */
export function Fieldset({ layout = "stack", className, ...props }: ComponentProps<"fieldset"> & { layout?: keyof typeof fieldsetLayouts }) {
  return <fieldset className={cn("col-span-full min-w-0 rounded-lg border border-line p-3 sm:p-4", fieldsetLayouts[layout], className)} {...props} />;
}

export function Legend({ className, ...props }: ComponentProps<"legend">) {
  return <legend className={cn("px-1 text-sm font-semibold", className)} {...props} />;
}
