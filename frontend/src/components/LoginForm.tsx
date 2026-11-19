"use client";

import { useLocale, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError, loadSession, login } from "@/lib/auth";

export function LoginForm() {
  const t = useTranslations("Login");
  const locale = useLocale();
  const router = useRouter();
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (loadSession()) router.replace("/");
  }, [router]);

  async function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError(null);
    setPending(true);
    try {
      await login(email.trim(), password, locale);
      router.replace("/");
    } catch (e) {
      setError(e instanceof ApiError ? (e.detail ?? e.title) : t("networkError"));
      setPending(false);
    }
  }

  return (
    <section className="card login-card">
      <h1>{t("title")}</h1>
      <p className="muted">{t("intro")}</p>
      <form onSubmit={onSubmit} noValidate>
        <label htmlFor="email">{t("email")}</label>
        <input
          id="email"
          type="email"
          autoComplete="username"
          inputMode="email"
          required
          value={email}
          onChange={(e) => setEmail(e.target.value)}
        />
        <label htmlFor="password">{t("password")}</label>
        <input
          id="password"
          type="password"
          autoComplete="current-password"
          required
          value={password}
          onChange={(e) => setPassword(e.target.value)}
        />
        {error && (
          <p role="alert" className="form-error">
            {error}
          </p>
        )}
        <button type="submit" disabled={pending || !email || !password}>
          {pending ? t("submitting") : t("submit")}
        </button>
      </form>
    </section>
  );
}
