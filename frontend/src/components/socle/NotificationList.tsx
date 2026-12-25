"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { NOTIFICATION_CATEGORIES, notificationApi, type AppNotification } from "@/lib/socle";
import { toDate } from "@/lib/date";
import { Alerts, Badge, Button, Card, Checkbox, CheckField, Field, FilterBar, PageTitle, Select, TextLink } from "../ui";
import { useSession } from "../useSession";
import { NOTIFICATIONS_CHANGED } from "./NotificationBell";
import { SocleNav } from "./SocleNav";

const tone = { INFO: undefined, ATTENTION: "warn", CRITIQUE: "danger" } as const;

/** Notifications de l'utilisateur : non lues en évidence, lecture au clic ou en bloc. */
export function NotificationList() {
  const t = useTranslations("Socle");
  const format = useFormatter();
  const ctx = useSession();
  const [unreadOnly, setUnreadOnly] = useState(false);
  const [category, setCategory] = useState("");
  const [rows, setRows] = useState<AppNotification[] | null>(null);
  const [next, setNext] = useState<string | null>(null);
  const [unread, setUnread] = useState(0);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    notificationApi
      .list(ctx, { unread: unreadOnly ? 1 : undefined, category })
      .then((r) => {
        setRows(r.data);
        setNext(r.next_cursor);
        setUnread(r.unread_count);
      })
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, unreadOnly, category, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;

  const announce = (count: number) => {
    setUnread(count);
    window.dispatchEvent(new CustomEvent(NOTIFICATIONS_CHANGED, { detail: count }));
  };
  const markRead = async (n: AppNotification) => {
    if (n.read_at) return;
    try {
      const r = await notificationApi.read(session, n.id);
      setRows((list) => list?.map((x) => (x.id === n.id ? { ...x, read_at: new Date().toISOString() } : x)) ?? null);
      announce(r.unread_count);
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    }
  };
  const markAll = async () => {
    try {
      await notificationApi.readAll(session);
      const now = new Date().toISOString();
      setRows((list) => (unreadOnly ? [] : (list?.map((x) => ({ ...x, read_at: x.read_at ?? now })) ?? null)));
      announce(0);
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    }
  };
  const more = async () => {
    if (!next) return;
    const r = await notificationApi.list(session, { unread: unreadOnly ? 1 : undefined, category, cursor: next });
    setRows((list) => [...(list ?? []), ...r.data]);
    setNext(r.next_cursor);
  };

  return (
    <>
      <SocleNav user={session.user} current="notifications" />
      <PageTitle>{t("notifications.title")}</PageTitle>
      <p className="text-muted">{t("notifications.unread", { count: unread })}</p>
      <FilterBar>
        <CheckField>
          <Checkbox checked={unreadOnly} onChange={(e) => setUnreadOnly(e.target.checked)} /> {t("notifications.unreadOnly")}
        </CheckField>
        <Field>
          {t("notifications.category")}
          <Select value={category} onChange={(e) => setCategory(e.target.value)}>
            <option value="">{t("notifications.allCategories")}</option>
            {NOTIFICATION_CATEGORIES.map((c) => (
              <option key={c} value={c}>
                {t(`category.${c}`)}
              </option>
            ))}
          </Select>
        </Field>
        {unread > 0 && (
          <Button type="button" variant="secondary" onClick={() => void markAll()}>
            {t("notifications.markAll")}
          </Button>
        )}
      </FilterBar>
      <Alerts error={error} />
      {rows === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("notifications.empty")}</p>
      ) : (
        <ul className="space-y-3">
          {rows.map((n) => (
            <Card as="li" key={n.id} className={n.read_at ? "space-y-1 opacity-75" : "space-y-1 bg-accent-soft/60"}>
              <p className="text-sm text-muted">
                <Badge tone={tone[n.severity]}>{t(`category.${n.category}`)}</Badge> {format.dateTime(toDate(n.created_at), "withTime")}
              </p>
              <p>
                {n.link ? (
                  <TextLink href={n.link} onClick={() => void markRead(n)}>
                    <strong>{n.title}</strong>
                  </TextLink>
                ) : (
                  <strong>{n.title}</strong>
                )}
              </p>
              {n.body && <p className="text-sm">{n.body}</p>}
              {!n.read_at && (
                <Button type="button" variant="secondary" size="sm" onClick={() => void markRead(n)}>
                  {t("notifications.markRead")}
                </Button>
              )}
            </Card>
          ))}
        </ul>
      )}
      {next && (
        <Button type="button" variant="secondary" onClick={() => void more()}>
          {t("notifications.more")}
        </Button>
      )}
    </>
  );
}
