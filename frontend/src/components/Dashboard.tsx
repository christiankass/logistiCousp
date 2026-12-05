"use client";

import { useLocale, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiStatus } from "@/components/ApiStatus";
import { Link, useRouter } from "@/i18n/navigation";
import { ApiError, clearSession, fetchMe, loadSession, logout, saveSession, type Profile } from "@/lib/auth";

type State = { kind: "loading" } | { kind: "ready"; token: string; user: Profile };

/** Accueil après connexion ; sans session valide, renvoie vers /login. */
export function Dashboard() {
  const t = useTranslations("Dashboard");
  const locale = useLocale();
  const router = useRouter();
  const [state, setState] = useState<State>({ kind: "loading" });

  useEffect(() => {
    const session = loadSession();
    if (!session) {
      router.replace("/login");
      return;
    }
    // Mot de passe provisoire : il faut d'abord en choisir un nouveau.
    if (session.user.must_change_password) {
      router.replace("/password");
      return;
    }
    setState({ kind: "ready", token: session.token, user: session.user });
    // Profil rafraîchi dans la langue affichée ; jeton refusé : retour à la connexion.
    fetchMe(session.token, locale)
      .then((user) => {
        saveSession({ ...session, user });
        if (user.must_change_password) router.replace("/password");
        else setState({ kind: "ready", token: session.token, user });
      })
      .catch((e) => {
        if (e instanceof ApiError && e.status === 401) {
          clearSession();
          router.replace("/login");
        }
      });
  }, [locale, router]);

  if (state.kind === "loading") return <p className="muted">{t("loading")}</p>;
  const { user, token } = state;

  async function onLogout() {
    await logout(token, locale).catch(() => undefined);
    router.replace("/login");
  }

  return (
    <>
      <section className="hero">
        <h1>{t("welcome", { name: user.full_name })}</h1>
        <p className="muted">
          {user.email}
          {user.organization && ` · ${user.organization.code} – ${user.organization.name}`}
        </p>
        <Link href="/password" className="button-link secondary">
          {t("changePassword")}
        </Link>{" "}
        <button type="button" className="secondary" onClick={onLogout}>
          {t("logout")}
        </button>
      </section>

      <div className="grid">
        <section className="card">
          <h2>{t("rolesTitle")}</h2>
          {user.roles.length === 0 ? (
            <p className="muted">{t("noRole")}</p>
          ) : (
            <ul>
              {user.roles.map((r) => (
                <li key={`${r.code}-${r.scope_type}-${r.scope_id ?? ""}`}>
                  {r.name} <span className="muted">({t(`scopes.${r.scope_type}`)})</span>
                </li>
              ))}
            </ul>
          )}
        </section>

        <section className="card">
          <h2>{t("modulesTitle")}</h2>
          <ul>
            {user.modules.map((m) => (
              <li key={m.code}>{m.name}</li>
            ))}
          </ul>
          {user.modules.some((m) => m.code === "STK") && (user.capabilities ?? []).includes("stock.read") && (
            <p>
              <Link href="/stock" className="button-link">
                {t("openStock")}
              </Link>
            </p>
          )}
          {user.modules.some((m) => m.code === "DEM") && (user.capabilities ?? []).includes("request.read") && (
            <p>
              <Link href="/requests" className="button-link">
                {t("openRequests")}
              </Link>
            </p>
          )}
          {user.modules.some((m) => m.code === "ACH") &&
            ["purchase.read", "purchase.create", "purchase.receive"].some((c) => (user.capabilities ?? []).includes(c)) && (
              <p>
                <Link href="/procurement" className="button-link">
                  {t("openProcurement")}
                </Link>
              </p>
            )}
          {user.modules.some((m) => m.code === "PAT") && (user.capabilities ?? []).includes("asset.read") && (
            <p>
              <Link href="/assets" className="button-link">
                {t("openAssets")}
              </Link>
            </p>
          )}
          {user.modules.some((m) => m.code === "FLT") && ["fleet.read"].some((c) => (user.capabilities ?? []).includes(c)) && (
            <p>
              <Link href="/fleet" className="button-link">
                {t("openFleet")}
              </Link>
            </p>
          )}
          {user.modules.some((m) => m.code === "MNT") && ["maintenance.read"].some((c) => (user.capabilities ?? []).includes(c)) && (
            <p>
              <Link href="/maintenance" className="button-link">
                {t("openMaintenance")}
              </Link>
            </p>
          )}
          {user.modules.some((m) => m.code === "URG") && ["emergency.read"].some((c) => (user.capabilities ?? []).includes(c)) && (
            <p>
              <Link href="/emergencies" className="button-link">
                {t("openEmergencies")}
              </Link>
            </p>
          )}
          {user.modules.some((m) => m.code === "SOC") && ["audit.read"].some((c) => (user.capabilities ?? []).includes(c)) && (
            <p>
              <Link href="/admin/audit" className="button-link">
                {t("openAudit")}
              </Link>
            </p>
          )}
          {user.modules.some((m) => m.code === "SOC") && ["workflow.manage"].some((c) => (user.capabilities ?? []).includes(c)) && (
            <p>
              <Link href="/admin/workflows" className="button-link">
                {t("openWorkflows")}
              </Link>
            </p>
          )}
          {user.modules.some((m) => m.code === "SOC") && ["user.manage"].some((c) => (user.capabilities ?? []).includes(c)) && (
            <p>
              <Link href="/admin/users" className="button-link">
                {t("openUsers")}
              </Link>
            </p>
          )}
          {user.modules.some((m) => m.code === "SOC") && ["platform.admin"].some((c) => (user.capabilities ?? []).includes(c)) && (
            <p>
              <Link href="/admin/modules" className="button-link">
                {t("openModules")}
              </Link>
            </p>
          )}
          {user.modules.some((m) => m.code === "BI") && ["report.read"].some((c) => (user.capabilities ?? []).includes(c)) && (
            <p>
              <Link href="/reports" className="button-link">
                {t("openReports")}
              </Link>
            </p>
          )}
          <p className="muted">{t("comingSoon")}</p>
        </section>

        <ApiStatus />
      </div>
    </>
  );
}
