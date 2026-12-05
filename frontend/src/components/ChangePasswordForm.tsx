"use client";

import { useLocale, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { Link, useRouter } from "@/i18n/navigation";
import { ApiError, changePassword, loadSession, logout, type Session } from "@/lib/auth";

/**
 * Changement de son mot de passe. Obligatoire quand le mot de passe est
 * provisoire (première connexion, réinitialisation par un administrateur) :
 * les autres écrans renvoient ici tant que ce n'est pas fait.
 */
export function ChangePasswordForm() {
  const t = useTranslations("Password");
  const locale = useLocale();
  const router = useRouter();
  const [session, setSession] = useState<Session | null>(null);
  const [current, setCurrent] = useState("");
  const [password, setPassword] = useState("");
  const [confirmation, setConfirmation] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState(false);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    const s = loadSession();
    if (!s) router.replace("/login");
    else setSession((prev) => prev ?? s);
  }, [router]);

  if (!session) return null;
  const required = !!session.user.must_change_password;
  const mismatch = confirmation !== "" && password !== confirmation;

  async function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!session || mismatch) return;
    setError(null);
    setPending(true);
    try {
      const updated = await changePassword(session, locale, {
        current_password: current,
        password,
        password_confirmation: confirmation,
      });
      setSession(updated);
      setCurrent("");
      setPassword("");
      setConfirmation("");
      setDone(true);
      if (required) router.replace("/");
    } catch (e) {
      if (e instanceof ApiError && e.status === 401) {
        router.replace("/login");
        return;
      }
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    } finally {
      setPending(false);
    }
  }

  async function onLogout() {
    if (session) await logout(session.token, locale).catch(() => undefined);
    router.replace("/login");
  }

  return (
    <section className="card login-card">
      <h1>{t("title")}</h1>
      <p className={required ? "form-error" : "muted"} role={required ? "status" : undefined}>
        {required ? t("required") : t("intro")}
      </p>
      <form onSubmit={onSubmit} noValidate>
        <input type="email" autoComplete="username" value={session.user.email} readOnly hidden />
        <label htmlFor="current-password">{t("current")}</label>
        <input
          id="current-password"
          type="password"
          autoComplete="current-password"
          required
          value={current}
          onChange={(e) => setCurrent(e.target.value)}
        />
        <label htmlFor="new-password">{t("new")}</label>
        <input
          id="new-password"
          type="password"
          autoComplete="new-password"
          minLength={12}
          required
          aria-describedby="new-password-hint"
          value={password}
          onChange={(e) => setPassword(e.target.value)}
        />
        <span id="new-password-hint" className="small muted">
          {t("hint")}
        </span>
        <label htmlFor="confirm-password">{t("confirm")}</label>
        <input
          id="confirm-password"
          type="password"
          autoComplete="new-password"
          required
          value={confirmation}
          onChange={(e) => setConfirmation(e.target.value)}
        />
        {mismatch && <p className="form-error">{t("mismatch")}</p>}
        {error && (
          <p role="alert" className="form-error">
            {error}
          </p>
        )}
        {done && !required && <p role="status">{t("done")}</p>}
        <button type="submit" disabled={pending || !current || !password || !confirmation || mismatch}>
          {pending ? t("submitting") : t("submit")}
        </button>{" "}
        {required ? (
          <button type="button" className="secondary" onClick={onLogout}>
            {t("logout")}
          </button>
        ) : (
          <Link href="/" className="button-link secondary">
            {t("back")}
          </Link>
        )}
      </form>
    </section>
  );
}
