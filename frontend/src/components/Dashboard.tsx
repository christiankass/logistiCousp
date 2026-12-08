"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { biApi, type Indicator } from "@/lib/bi";
import { COUNT_LIMIT, SHORTCUTS, TASKS } from "@/lib/home";
import { IndicatorCard } from "./bi/IndicatorCard";
import { Icon } from "./shell/Icon";
import { hasCapability, useSession } from "./useSession";

/** Indicateurs repris du module Tableaux de bord sur l'accueil. */
const HOME_INDICATORS = ["stock_availability", "stockout", "expiring_value", "request_satisfaction", "fleet_availability", "maintenance_rate"];

type TaskState = { key: string; count: number; more: boolean };

/**
 * Accueil après connexion : ce qui attend l'utilisateur (validations,
 * réceptions, alertes), ses raccourcis et les indicateurs clés. Sans
 * session valide, renvoie vers /login (useSession).
 */
export function Dashboard() {
  const t = useTranslations("Home");
  const format = useFormatter();
  const ctx = useSession();
  const [tasks, setTasks] = useState<TaskState[] | null>(null);
  const [indicators, setIndicators] = useState<Indicator[] | null>(null);

  const user = ctx?.user;
  const visibleTasks = user ? TASKS.filter((d) => d.show(user)) : [];
  const shortcuts = user ? SHORTCUTS.filter((s) => s.show(user)) : [];
  const showKpis = !!user && user.modules.some((m) => m.code === "BI") && hasCapability(user, "report.read");
  const taskKeys = visibleTasks.map((d) => d.key).join(",");

  useEffect(() => {
    if (!ctx) return;
    let alive = true;
    const defs = TASKS.filter((d) => d.show(ctx.user));
    // Une vue en erreur (droit retiré, réseau) n'empêche pas d'afficher les autres.
    Promise.all(defs.map((d) => d.load(ctx).then((c) => ({ key: d.key, ...c })).catch(() => null))).then((r) => {
      if (alive) setTasks(r.filter((x): x is TaskState => x !== null));
    });
    return () => {
      alive = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ctx?.token, ctx?.locale, taskKeys]);

  useEffect(() => {
    if (!ctx || !showKpis) return;
    let alive = true;
    biApi
      .summary(ctx, {})
      .then((r) => alive && setIndicators(r.data.indicators.filter((i) => HOME_INDICATORS.includes(i.code))))
      .catch(() => alive && setIndicators([]));
    return () => {
      alive = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ctx?.token, ctx?.locale, showKpis]);

  if (!ctx || !user) return <p className="muted">{t("loading")}</p>;

  const pending = (tasks ?? []).filter((s) => s.count > 0);

  return (
    <div className="home">
      <header className="page-head">
        <p className="eyebrow">{format.dateTime(new Date(), { weekday: "long", day: "numeric", month: "long", year: "numeric" })}</p>
        <h1>{t("welcome", { name: user.full_name })}</h1>
        <p className="muted">{user.organization ? t("intro", { org: user.organization.name }) : t("introNoOrg")}</p>
      </header>

      {visibleTasks.length > 0 && (
        <section aria-labelledby="home-tasks">
          <h2 id="home-tasks" className="section-title">{t("tasks.title")}</h2>
          {tasks === null ? (
            <p className="muted">{t("tasks.loading")}</p>
          ) : pending.length === 0 ? (
            <div className="card empty-state">
              <span className="empty-icon"><Icon name="check" size={22} /></span>
              <div>
                <p className="strong">{t("tasks.none")}</p>
                <p className="small muted">{t("tasks.noneHint")}</p>
              </div>
            </div>
          ) : (
            <ul className="task-grid">
              {pending.map((s) => {
                const d = TASKS.find((x) => x.key === s.key)!;
                return (
                  <li key={s.key}>
                    <Link href={d.href} className={`task-card${d.tone ? ` ${d.tone}` : ""}`}>
                      <span className="task-icon"><Icon name={d.icon} size={22} /></span>
                      <span className="task-count">{s.more ? `${COUNT_LIMIT}+` : s.count}</span>
                      <span className="task-label">{t(`tasks.items.${s.key}` as "tasks.items.stockAlerts", { count: s.count })}</span>
                      <span className="task-go small">{t("tasks.open")} <Icon name="arrow" size={16} /></span>
                    </Link>
                  </li>
                );
              })}
            </ul>
          )}
        </section>
      )}

      {shortcuts.length > 0 && (
        <section aria-labelledby="home-shortcuts">
          <h2 id="home-shortcuts" className="section-title">{t("shortcuts.title")}</h2>
          <ul className="shortcut-list">
            {shortcuts.map((s) => (
              <li key={s.key}>
                <Link href={s.href} className="shortcut">
                  <Icon name={s.icon} size={18} />
                  <span>{t(`shortcuts.items.${s.key}` as "shortcuts.items.newRequest")}</span>
                </Link>
              </li>
            ))}
          </ul>
        </section>
      )}

      {showKpis && (
        <section aria-labelledby="home-kpis">
          <div className="section-head">
            <h2 id="home-kpis" className="section-title">{t("kpis.title")}</h2>
            <Link href="/reports" className="small">{t("kpis.more")} →</Link>
          </div>
          {indicators === null ? (
            <p className="muted">{t("kpis.loading")}</p>
          ) : indicators.length === 0 ? (
            <p className="muted">{t("kpis.empty")}</p>
          ) : (
            <div className="grid kpis">
              {indicators.map((i) => (
                <IndicatorCard key={i.code} indicator={i} compact />
              ))}
            </div>
          )}
        </section>
      )}

      {visibleTasks.length === 0 && shortcuts.length === 0 && !showKpis && (
        <div className="card empty-state">
          <p>{user.roles.length === 0 ? t("noRole") : t("nothing")}</p>
        </div>
      )}
    </div>
  );
}
