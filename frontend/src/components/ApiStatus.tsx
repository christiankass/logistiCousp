"use client";

import { useFormatter, useLocale, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { fetchHealth } from "@/lib/api";
import { Card } from "./ui/Card";
import { cn } from "./ui/cn";

type State = { kind: "checking" } | { kind: "ok" | "fail"; at: Date };

export function ApiStatus() {
  const t = useTranslations("ApiStatus");
  const format = useFormatter();
  const locale = useLocale();
  const [state, setState] = useState<State>({ kind: "checking" });

  useEffect(() => {
    const controller = new AbortController();
    fetchHealth(locale, controller.signal)
      .then((h) => setState({ kind: h.status === "ok" ? "ok" : "fail", at: new Date() }))
      .catch(() => {
        if (!controller.signal.aborted) setState({ kind: "fail", at: new Date() });
      });
    return () => controller.abort();
  }, [locale]);

  return (
    <Card aria-live="polite">
      <h2 className="text-lg font-semibold">{t("title")}</h2>
      {state.kind === "checking" ? (
        <p>{t("checking")}</p>
      ) : (
        <>
          <p className={cn("font-semibold", state.kind === "ok" ? "text-success" : "text-danger")}>{t(state.kind)}</p>
          <p className="text-muted">{t("checkedAt", { date: format.dateTime(state.at, "withTime") })}</p>
        </>
      )}
    </Card>
  );
}
