import type { ComponentProps } from "react";
import { Link } from "@/i18n/navigation";
import { cn } from "./cn";

type Variant = "primary" | "secondary" | "danger";
type Size = "md" | "sm";
type Look = { variant?: Variant; size?: Size };

const base =
  "inline-flex items-center justify-center gap-2 rounded-lg border text-center font-medium transition-colors " +
  "focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent " +
  "disabled:cursor-not-allowed disabled:opacity-60";

const variants: Record<Variant, string> = {
  primary: "border-accent bg-accent text-white enabled:hover:bg-accent-strong [a&]:hover:bg-accent-strong",
  secondary: "border-accent/40 bg-surface text-accent enabled:hover:bg-accent-soft [a&]:hover:bg-accent-soft",
  danger: "border-danger bg-danger text-white enabled:hover:bg-danger-strong focus-visible:outline-danger",
};

const sizes: Record<Size, string> = {
  md: "min-h-10 px-4 py-2",
  sm: "min-h-8 px-2.5 py-1 text-sm",
};

const look = ({ variant = "primary", size = "md" }: Look) => cn(base, variants[variant], sizes[size]);

export function Button({ variant, size, className, ...props }: ComponentProps<"button"> & Look) {
  return <button className={cn("cursor-pointer", look({ variant, size }), className)} {...props} />;
}

/** Lien de navigation présenté comme un bouton. */
export function ButtonLink({ variant, size, className, ...props }: ComponentProps<typeof Link> & Look) {
  return <Link className={cn(look({ variant, size }), className)} {...props} />;
}

/** Rangée de boutons, qui passe à la ligne sur petit écran. */
export function ButtonGroup({ className, ...props }: ComponentProps<"div">) {
  return <div className={cn("flex flex-wrap items-center gap-2", className)} {...props} />;
}
