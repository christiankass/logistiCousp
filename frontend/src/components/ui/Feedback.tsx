import type { ComponentProps, ReactNode } from "react";
import { cn } from "./cn";

export type Tone = "ok" | "warn" | "danger";

const badgeTones: Record<Tone, string> = {
  ok: "border-success/30 bg-success/8 text-success",
  warn: "border-warning/30 bg-warning/8 text-warning",
  danger: "border-danger/30 bg-danger/8 text-danger",
};

/** Pastille de statut traduite ; neutre sans `tone`. */
export function Badge({ tone, className, ...props }: ComponentProps<"span"> & { tone?: Tone }) {
  return (
    <span
      className={cn(
        "inline-block rounded-full border px-2 py-0.5 align-middle text-xs font-medium tracking-normal whitespace-nowrap",
        tone ? badgeTones[tone] : "border-line bg-canvas text-muted",
        className,
      )}
      {...props}
    />
  );
}

const alertTones = {
  success: "bg-success/10 text-success",
  danger: "bg-danger/10 text-danger",
};

/** Message sur fond teinté. Le rôle ARIA (status, alert) reste au choix de l'appelant. */
export function Alert({ tone, className, ...props }: ComponentProps<"p"> & { tone: keyof typeof alertTones }) {
  return <p className={cn("rounded-lg px-3 py-2 text-sm font-medium", alertTones[tone], className)} {...props} />;
}

/** Message de réussite et message d'erreur d'une page. */
export function Alerts({ notice, error }: { notice?: ReactNode; error?: ReactNode }) {
  return (
    <>
      {notice && (
        <Alert tone="success" role="status">
          {notice}
        </Alert>
      )}
      {error && (
        <Alert tone="danger" role="alert">
          {error}
        </Alert>
      )}
    </>
  );
}
