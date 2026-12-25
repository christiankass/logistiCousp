"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { biApi, type Indicator } from "@/lib/bi";
import { COUNT_LIMIT, SHORTCUTS, TASKS } from "@/lib/home";
import { IndicatorCard } from "./bi/IndicatorCard";
import { Icon } from "./shell/Icon";
import { Card, CardGrid, cn, PageTitle, SectionTitle, TextLink } from "./ui";
import { hasCapability, useSession } from "./useSession";

/** Indicateurs repris du module Tableaux de bord sur l'accueil. */
const HOME_INDICATORS = ["stock_availability", "stockout", "expiring_value", "request_satisfaction", "fleet_availability", "maintenance_rate"];

const taskCard =
  "grid h-full grid-cols-[auto_1fr] grid-rows-[auto_auto_1fr] items-center gap-x-3 gap-y-2 rounded-xl border border-line bg-surface p-3 shadow-card transition " +
  "hover:border-accent hover:shadow-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent sm:p-4";

const shortcut =
  "inline-flex min-h-10 items-center gap-2 rounded-full border border-line bg-surface px-4 py-2 text-sm font-medium transition-colors " +
  "hover:border-accent hover:text-accent focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent [&>svg]:text-accent";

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

  if (!ctx || !user) return <p className="text-muted">{t("loading")}</p>;

  const pending = (tasks ?? []).filter((s) => s.count > 0);

  return (
    <div className="space-y-8">
      <header className="space-y-1">
        <p className="text-xs font-semibold tracking-wider text-accent uppercase">{format.dateTime(new Date(), { weekday: "long", day: "numeric", month: "long", year: "numeric" })}</p>
        <PageTitle className="sm:text-3xl">{t("welcome", { name: user.full_name })}</PageTitle>
        <p className="text-muted">{user.organization ? t("intro", { org: user.organization.name }) : t("introNoOrg")}</p>
      </header>

      {visibleTasks.length > 0 && (
        <section aria-labelledby="home-tasks" className="space-y-3">
          <SectionTitle id="home-tasks">{t("tasks.title")}</SectionTitle>
          {tasks === null ? (
            <p className="text-muted">{t("tasks.loading")}</p>
          ) : pending.length === 0 ? (
            <Card as="div" className="flex items-center gap-3 space-y-0">
              <span className="grid size-10 shrink-0 place-items-center rounded-full bg-accent-soft text-success"><Icon name="check" size={22} /></span>
              <div>
                <p className="font-semibold">{t("tasks.none")}</p>
                <p className="text-sm text-muted">{t("tasks.noneHint")}</p>
              </div>
            </Card>
          ) : (
            <ul className="grid grid-cols-1 gap-3 min-[24rem]:grid-cols-2 md:grid-cols-3 xl:grid-cols-4">
              {pending.map((s) => {
                const d = TASKS.find((x) => x.key === s.key)!;
                return (
                  <li key={s.key}>
                    <Link href={d.href} className={taskCard}>
                      <span className={cn("grid size-10 place-items-center rounded-lg", d.tone === "danger" ? "bg-danger/10 text-danger" : "bg-accent-soft text-accent")}><Icon name={d.icon} size={22} /></span>
                      <span className="text-2xl leading-none font-bold tabular-nums sm:text-3xl">{s.more ? `${COUNT_LIMIT}+` : s.count}</span>
                      <span className="col-span-2 font-medium">{t(`tasks.items.${s.key}` as "tasks.items.stockAlerts", { count: s.count })}</span>
                      <span className="col-span-2 inline-flex items-center gap-1 self-end text-sm text-accent">{t("tasks.open")} <Icon name="arrow" size={16} /></span>
                    </Link>
                  </li>
                );
              })}
            </ul>
          )}
        </section>
      )}

      {shortcuts.length > 0 && (
        <section aria-labelledby="home-shortcuts" className="space-y-3">
          <SectionTitle id="home-shortcuts">{t("shortcuts.title")}</SectionTitle>
          <ul className="flex flex-wrap gap-2">
            {shortcuts.map((s) => (
              <li key={s.key}>
                <Link href={s.href} className={shortcut}>
                  <Icon name={s.icon} size={18} />
                  <span>{t(`shortcuts.items.${s.key}` as "shortcuts.items.newRequest")}</span>
                </Link>
              </li>
            ))}
          </ul>
        </section>
      )}

      {showKpis && (
        <section aria-labelledby="home-kpis" className="space-y-3">
          <div className="flex items-baseline justify-between gap-4">
            <SectionTitle id="home-kpis">{t("kpis.title")}</SectionTitle>
            <TextLink href="/reports" className="text-sm">{t("kpis.more")} →</TextLink>
          </div>
          {indicators === null ? (
            <p className="text-muted">{t("kpis.loading")}</p>
          ) : indicators.length === 0 ? (
            <p className="text-muted">{t("kpis.empty")}</p>
          ) : (
            <CardGrid dense>
              {indicators.map((i) => (
                <IndicatorCard key={i.code} indicator={i} compact />
              ))}
            </CardGrid>
          )}
        </section>
      )}

      {visibleTasks.length === 0 && shortcuts.length === 0 && !showKpis && (
        <Card as="div">
          <p>{user.roles.length === 0 ? t("noRole") : t("nothing")}</p>
        </Card>
      )}
    </div>
  );
}
