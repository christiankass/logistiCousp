"use client";

import { useLocale, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError, changePassword, loadSession, logout, type Session } from "@/lib/auth";
import { Alert, Button, ButtonGroup, ButtonLink, Card, Field, Input, PageTitle } from "./ui";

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
    <Card className="mx-auto mt-4 max-w-md sm:mt-10 sm:p-8">
      <PageTitle>{t("title")}</PageTitle>
      <p className={required ? "font-medium text-danger" : "text-muted"} role={required ? "status" : undefined}>
        {required ? t("required") : t("intro")}
      </p>
      <form onSubmit={onSubmit} noValidate className="space-y-4 pt-2">
        <input type="email" autoComplete="username" value={session.user.email} readOnly hidden />
        <Field htmlFor="current-password">
          {t("current")}
          <Input
            id="current-password"
            type="password"
            autoComplete="current-password"
            required
            value={current}
            onChange={(e) => setCurrent(e.target.value)}
          />
        </Field>
        <Field htmlFor="new-password">
          {t("new")}
          <Input
            id="new-password"
            type="password"
            autoComplete="new-password"
            minLength={12}
            required
            aria-describedby="new-password-hint"
            value={password}
            onChange={(e) => setPassword(e.target.value)}
          />
        </Field>
        <p id="new-password-hint" className="-mt-3 text-sm text-muted">
          {t("hint")}
        </p>
        <Field htmlFor="confirm-password">
          {t("confirm")}
          <Input
            id="confirm-password"
            type="password"
            autoComplete="new-password"
            required
            value={confirmation}
            onChange={(e) => setConfirmation(e.target.value)}
          />
        </Field>
        {mismatch && <Alert tone="danger">{t("mismatch")}</Alert>}
        {error && (
          <Alert tone="danger" role="alert">
            {error}
          </Alert>
        )}
        {done && !required && <Alert tone="success" role="status">{t("done")}</Alert>}
        <ButtonGroup>
          <Button type="submit" disabled={pending || !current || !password || !confirmation || mismatch}>
            {pending ? t("submitting") : t("submit")}
          </Button>
          {required ? (
            <Button type="button" variant="secondary" onClick={onLogout}>
              {t("logout")}
            </Button>
          ) : (
            <ButtonLink href="/" variant="secondary">
              {t("back")}
            </ButtonLink>
          )}
        </ButtonGroup>
      </form>
    </Card>
  );
}
