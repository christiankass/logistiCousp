import type { ComponentProps } from "react";
import { surface } from "./Card";
import { cn } from "./cn";

type Align = "left" | "right" | "center";

const alignment: Record<Align, string> = {
  left: "text-left",
  right: "text-right whitespace-nowrap tabular-nums",
  center: "text-center",
};

/**
 * Tableau dans un cadre qui défile horizontalement sur petit écran.
 * `plain` retire le cadre, pour un tableau déjà placé dans une carte.
 */
export function Table({ plain = false, className, ...props }: ComponentProps<"table"> & { plain?: boolean }) {
  return (
    <div className={cn("overflow-x-auto", !plain && surface, className)}>
      <table className="w-full border-collapse text-sm [&>tbody>tr:last-child>*]:border-b-0 [&>tfoot>tr>*]:border-t [&>tfoot>tr>*]:font-semibold" {...props} />
    </div>
  );
}

/** Ligne de tableau ; `dimmed` pour un élément inactif ou annulé. */
export function Tr({ dimmed = false, className, ...props }: ComponentProps<"tr"> & { dimmed?: boolean }) {
  return <tr className={cn("[tbody>&]:hover:bg-canvas", dimmed && "opacity-60", className)} {...props} />;
}

export function Th({ align = "left", className, ...props }: Omit<ComponentProps<"th">, "align"> & { align?: Align }) {
  return (
    <th
      className={cn("border-b border-line px-3 py-2.5 align-top text-xs font-semibold tracking-wide text-muted uppercase", alignment[align], className)}
      {...props}
    />
  );
}

export function Td({ align = "left", className, ...props }: Omit<ComponentProps<"td">, "align"> & { align?: Align }) {
  return <td className={cn("border-b border-line px-3 py-2.5 align-top", alignment[align], className)} {...props} />;
}
