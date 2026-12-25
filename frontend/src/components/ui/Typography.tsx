import type { ComponentProps } from "react";
import { Link } from "@/i18n/navigation";
import { cn } from "./cn";

/** Titre de page (un seul par écran). */
export function PageTitle({ className, ...props }: ComponentProps<"h1">) {
  return <h1 className={cn("text-2xl font-bold tracking-tight text-balance", className)} {...props} />;
}

/** Titre d'une carte ou d'une section. */
export function SectionTitle({ className, ...props }: ComponentProps<"h2">) {
  return <h2 className={cn("text-lg font-semibold", className)} {...props} />;
}

/** Sous-titre à l'intérieur d'une section ou d'un formulaire. */
export function SubTitle({ className, ...props }: ComponentProps<"h3">) {
  return <h3 className={cn("font-semibold", className)} {...props} />;
}

export function TextLink({ className, ...props }: ComponentProps<typeof Link>) {
  return (
    <Link
      className={cn(
        "rounded-sm text-accent underline decoration-accent/30 underline-offset-3 hover:decoration-accent",
        "focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent",
        className,
      )}
      {...props}
    />
  );
}

/** Liste à puces, ou numérotée avec `ordered`. */
export function List({ ordered = false, className, ...props }: ComponentProps<"ul"> & { ordered?: boolean }) {
  const style = cn("space-y-2 pl-5 marker:text-muted", ordered ? "list-decimal" : "list-disc", className);
  return ordered ? <ol className={style} {...(props as ComponentProps<"ol">)} /> : <ul className={style} {...props} />;
}
