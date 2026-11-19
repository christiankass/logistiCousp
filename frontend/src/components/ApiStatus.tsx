"use client";

import { useFormatter, useLocale, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { fetchHealth } from "@/lib/api";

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
    <section className="card" aria-live="polite">
      <h2>{t("title")}</h2>
      {state.kind === "checking" ? (
        <p>{t("checking")}</p>
      ) : (
        <>
          <p className={`status status-${state.kind}`}>{t(state.kind)}</p>
          <p className="muted">{t("checkedAt", { date: format.dateTime(state.at, "withTime") })}</p>
        </>
      )}
    </section>
  );
}
