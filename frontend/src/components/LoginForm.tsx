"use client";

import { useLocale, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError, homeFor, loadSession, login } from "@/lib/auth";
import { Alert, Button, Card, Field, Input, PageTitle } from "./ui";

export function LoginForm() {
  const t = useTranslations("Login");
  const locale = useLocale();
  const router = useRouter();
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    const session = loadSession();
    if (session) router.replace(homeFor(session.user));
  }, [router]);

  async function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError(null);
    setPending(true);
    try {
      const session = await login(email.trim(), password, locale);
      // Mot de passe provisoire : écran de changement avant tout le reste.
      router.replace(homeFor(session.user));
    } catch (e) {
      setError(e instanceof ApiError ? (e.detail ?? e.title) : t("networkError"));
      setPending(false);
    }
  }

  return (
    <Card className="mx-auto mt-4 max-w-md sm:mt-10 sm:p-8">
      <PageTitle>{t("title")}</PageTitle>
      <p className="text-muted">{t("intro")}</p>
      <form onSubmit={onSubmit} noValidate className="space-y-4 pt-2">
        <Field htmlFor="email">
          {t("email")}
          <Input
            id="email"
            type="email"
            autoComplete="username"
            inputMode="email"
            required
            value={email}
            onChange={(e) => setEmail(e.target.value)}
          />
        </Field>
        <Field htmlFor="password">
          {t("password")}
          <Input
            id="password"
            type="password"
            autoComplete="current-password"
            required
            value={password}
            onChange={(e) => setPassword(e.target.value)}
          />
        </Field>
        {error && (
          <Alert tone="danger" role="alert">
            {error}
          </Alert>
        )}
        <Button type="submit" className="w-full" disabled={pending || !email || !password}>
          {pending ? t("submitting") : t("submit")}
        </Button>
      </form>
    </Card>
  );
}
