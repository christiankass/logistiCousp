"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { moduleApi, type OrgModules } from "@/lib/admin";
import { Alerts, Checkbox, PageTitle, Table, Td, Th, Tr } from "../ui";
import { useSession } from "../useSession";
import { SocleNav } from "./SocleNav";

/**
 * Modules activés par organisation (INSP, COUSP…) : une case par module et
 * par organisation. Le socle reste toujours actif.
 */
export function ModuleAdmin() {
  const t = useTranslations("Socle");
  const format = useFormatter();
  const ctx = useSession();
  const [orgs, setOrgs] = useState<OrgModules[] | null>(null);
  const [pending, setPending] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    moduleApi.list(ctx).then(setOrgs).catch((e: unknown) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;

  const toggle = async (org: OrgModules, code: string, name: string, enabled: boolean) => {
    setPending(`${org.id}-${code}`);
    setError(null);
    setNotice(null);
    try {
      const updated = await moduleApi.set(session, org.id, code, enabled);
      setOrgs((list) => list?.map((o) => (o.id === updated.id ? updated : o)) ?? null);
      setNotice(t(enabled ? "modules.enabled" : "modules.disabled", { module: name, org: org.code }));
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    } finally {
      setPending(null);
    }
  };

  const modules = orgs?.[0]?.modules ?? [];
  return (
    <>
      <SocleNav user={session.user} current="modules" />
      <PageTitle>{t("modules.title")}</PageTitle>
      <p className="text-muted">{t("modules.intro")}</p>
      <Alerts error={error} notice={notice} />
      {orgs === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("modules.module")}</Th>
              {orgs.map((o) => (
                <Th key={o.id} align="center" title={o.name}>{o.code}</Th>
              ))}
            </Tr>
          </thead>
          <tbody>
            {modules.map((m) => (
              <Tr key={m.code}>
                <Td>
                  {m.name} <span className="text-xs text-muted">{m.code}</span>
                  {m.locked && <><br /><span className="text-xs text-muted">{t("modules.locked")}</span></>}
                </Td>
                {orgs.map((o) => {
                  const state = o.modules.find((x) => x.code === m.code);
                  const enabled = state?.enabled ?? false;
                  return (
                    <Td key={o.id} align="center">
                      <Checkbox
                        aria-label={t("modules.toggle", { module: m.name, org: o.code })}
                        checked={enabled}
                        disabled={pending !== null || (m.locked && enabled)}
                        title={state?.enabled_at ? t("modules.since", { date: format.dateTime(new Date(state.enabled_at), { dateStyle: "short" }) }) : undefined}
                        onChange={(e) => toggle(o, m.code, m.name, e.target.checked)}
                      />
                    </Td>
                  );
                })}
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
      <p className="text-sm text-muted">{t("modules.hint")}</p>
    </>
  );
}
