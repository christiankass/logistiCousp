"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useCallback, useEffect, useState, type FormEvent } from "react";
import { ApiError } from "@/lib/auth";
import {
  scopeChoices, userApi, type AdminUser, type RoleInput, type ScopeType, type UserOptions, type UserPatch, type UserStatus,
} from "@/lib/admin";
import { Alerts, Badge } from "../common/ui";
import { useSession, type SessionContext } from "../useSession";
import { SocleNav } from "./SocleNav";

const STATUS_TONE: Record<UserStatus, string | undefined> = { ACTIF: "ok", SUSPENDU: "warn", DESACTIVE: "danger" };

/** Comptes utilisateurs (US-103) et rôles × périmètres (US-104). */
export function UserAdmin() {
  const t = useTranslations("Socle");
  const format = useFormatter();
  const ctx = useSession();
  const [options, setOptions] = useState<UserOptions | null>(null);
  const [rows, setRows] = useState<AdminUser[] | null>(null);
  const [filters, setFilters] = useState({ organization_id: "", status: "", q: "" });
  const [selected, setSelected] = useState<AdminUser | "new" | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const fail = useCallback((e: unknown) => setError(e instanceof ApiError ? e.userMessage : t("networkError")), [t]);
  const reload = useCallback(
    (session: SessionContext, f: typeof filters) => userApi.list(session, f).then(setRows).catch(fail),
    [fail],
  );

  useEffect(() => {
    if (!ctx) return;
    userApi.options(ctx).then(setOptions).catch(fail);
    reload(ctx, { organization_id: "", status: "", q: "" });
  }, [ctx, fail, reload]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  const search = (e: FormEvent) => {
    e.preventDefault();
    setError(null);
    reload(session, filters);
  };
  const saved = (u: AdminUser, message: string) => {
    setNotice(message);
    setSelected(u);
    setRows((list) => (list === null ? [u] : list.some((r) => r.id === u.id) ? list.map((r) => (r.id === u.id ? u : r)) : [u, ...list]));
  };

  return (
    <>
      <SocleNav user={session.user} current="users" />
      <h1>{t("users.title")}</h1>
      <p className="muted">{t("users.intro")}</p>
      <Alerts error={error} notice={notice} />

      <form className="filters" onSubmit={search}>
        <label>
          {t("users.organization")}
          <select value={filters.organization_id} onChange={(e) => setFilters({ ...filters, organization_id: e.target.value })}>
            <option value="">{t("users.all")}</option>
            {options?.organizations.map((o) => (
              <option key={o.id} value={o.id}>{o.code}</option>
            ))}
          </select>
        </label>
        <label>
          {t("users.status")}
          <select value={filters.status} onChange={(e) => setFilters({ ...filters, status: e.target.value })}>
            <option value="">{t("users.all")}</option>
            {(options?.statuses ?? []).map((s) => (
              <option key={s} value={s}>{t(`userStatus.${s}`)}</option>
            ))}
          </select>
        </label>
        <label>
          {t("users.search")}
          <input type="search" value={filters.q} onChange={(e) => setFilters({ ...filters, q: e.target.value })} placeholder={t("users.searchHint")} />
        </label>
        <button type="submit">{t("users.apply")}</button>
        {options && selected === null && (
          <button type="button" className="secondary" onClick={() => { setNotice(null); setSelected("new"); }}>
            {t("users.new")}
          </button>
        )}
      </form>

      {selected === "new" && options && (
        <NewUserForm ctx={session} options={options} onCancel={() => setSelected(null)} onSaved={(u) => saved(u, t("users.created", { name: u.full_name }))} />
      )}
      {selected !== null && selected !== "new" && options && (
        <UserEditor key={selected.id} ctx={session} options={options} user={selected} onClose={() => setSelected(null)}
          onSaved={(u, message) => saved(u, message)} />
      )}

      {rows === null ? (
        <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("users.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("users.name")}</th>
                <th>{t("users.organization")}</th>
                <th>{t("users.roles")}</th>
                <th>{t("users.status")}</th>
                <th>{t("users.lastLogin")}</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {rows.map((u) => (
                <tr key={u.id}>
                  <td>
                    <strong>{u.full_name}</strong>
                    <br />
                    <span className="muted small">{u.email}</span>
                  </td>
                  <td>{u.organization.code}</td>
                  <td>
                    {u.roles.length === 0 ? <span className="muted small">{t("users.noRole")}</span> : u.roles.map((r) => (
                      <span key={r.id} className="nowrap">
                        <Badge tone={r.current ? undefined : "warn"}>{r.role.name}</Badge>{" "}
                        <span className="muted small">{scopeText(t, r.scope_type, r.scope_label)}</span>{" "}
                      </span>
                    ))}
                  </td>
                  <td><StatusBadges t={t} user={u} /></td>
                  <td className="small">{u.last_login_at ? format.dateTime(new Date(u.last_login_at), { dateStyle: "short", timeStyle: "short" }) : t("users.never")}</td>
                  <td>
                    <button type="button" className="secondary small" onClick={() => { setNotice(null); setSelected(u); }}>
                      {t("users.manage")}
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}

type T = ReturnType<typeof useTranslations<"Socle">>;

/** Statut du compte, motif d'une suspension automatique et mot de passe provisoire. */
function StatusBadges({ t, user }: { t: T; user: AdminUser }) {
  const inactive = user.status === "SUSPENDU" && user.status_reason === "INACTIVITE";
  return (
    <>
      <Badge tone={STATUS_TONE[user.status]}>{inactive ? t("users.suspendedInactive") : t(`userStatus.${user.status}`)}</Badge>
      {user.must_change_password && (
        <>
          {" "}
          <Badge>{t("users.temporaryPassword")}</Badge>
        </>
      )}
    </>
  );
}

function scopeText(t: T, type: ScopeType, label: string | null): string {
  return type === "PLATEFORME" || !label ? t(`scopeType.${type}`) : `${label} (${t(`scopeType.${type}`).toLowerCase()})`;
}

/** Choix d'un rôle sur un périmètre : type puis organisation, province, site, entrepôt ou direction. */
function RolePicker({ options, orgId, value, onChange, prefix }: {
  options: UserOptions; orgId: number; value: RoleInput; onChange: (v: RoleInput) => void; prefix?: string;
}) {
  const t = useTranslations("Socle.users");
  const ts = useTranslations("Socle.scopeType");
  const choices = scopeChoices(options, value.scope_type, orgId);
  return (
    <>
      <label>
        {prefix ? `${prefix} – ` : ""}{t("role")}
        <select value={value.role} onChange={(e) => onChange({ ...value, role: e.target.value })}>
          {options.roles.map((r) => (
            <option key={r.code} value={r.code}>{r.name}</option>
          ))}
        </select>
      </label>
      <label>
        {t("scopeType")}
        <select value={value.scope_type} onChange={(e) => {
          const type = e.target.value as ScopeType;
          onChange({ ...value, scope_type: type, scope_id: scopeChoices(options, type, orgId)[0]?.id ?? null });
        }}>
          {options.scope_types.map((s) => (
            <option key={s} value={s}>{ts(s)}</option>
          ))}
        </select>
      </label>
      {value.scope_type !== "PLATEFORME" && (
        <label>
          {t("scope")}
          <select value={value.scope_id ?? ""} onChange={(e) => onChange({ ...value, scope_id: e.target.value === "" ? null : Number(e.target.value) })}>
            {choices.length === 0 && <option value="">{t("noScope")}</option>}
            {choices.map((c) => (
              <option key={c.id} value={c.id}>{c.label}</option>
            ))}
          </select>
        </label>
      )}
    </>
  );
}

function defaultRole(options: UserOptions, orgId: number): RoleInput {
  return { role: options.roles.find((r) => r.code === "DEMANDEUR")?.code ?? options.roles[0]?.code ?? "", scope_type: "ORGANISATION", scope_id: orgId };
}

function NewUserForm({ ctx, options, onCancel, onSaved }: {
  ctx: SessionContext; options: UserOptions; onCancel: () => void; onSaved: (u: AdminUser) => void;
}) {
  const t = useTranslations("Socle");
  const [orgId, setOrgId] = useState(options.organizations[0]?.id ?? 0);
  const [form, setForm] = useState({ full_name: "", email: "", matricule: "", phone: "", department_id: "", preferred_locale: ctx.locale === "en" ? "en" : "fr", password: "" });
  const [withRole, setWithRole] = useState(true);
  const [role, setRole] = useState<RoleInput>(defaultRole(options, orgId));
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);
  const set = (k: keyof typeof form) => (e: { target: { value: string } }) => setForm({ ...form, [k]: e.target.value });

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setPending(true);
    setError(null);
    try {
      const user = await userApi.create(ctx, {
        organization_id: orgId, full_name: form.full_name, email: form.email, password: form.password,
        matricule: form.matricule || null, phone: form.phone || null, department_id: form.department_id ? Number(form.department_id) : null,
        preferred_locale: form.preferred_locale as "fr" | "en", roles: withRole ? [role] : [],
      });
      onSaved(user);
    } catch (err) {
      setError(err instanceof ApiError ? err.userMessage : t("networkError"));
      setPending(false);
    }
  };

  return (
    <form className="card form-grid" onSubmit={submit}>
      <h2 className="wide">{t("users.new")}</h2>
      <div className="wide"><Alerts error={error} /></div>
      <label>
        {t("users.organization")}
        <select value={orgId} onChange={(e) => { const id = Number(e.target.value); setOrgId(id); setRole(defaultRole(options, id)); setForm({ ...form, department_id: "" }); }}>
          {options.organizations.map((o) => (
            <option key={o.id} value={o.id}>{o.code}</option>
          ))}
        </select>
      </label>
      <IdentityFields t={t} options={options} orgId={orgId} form={form} set={set} />
      <label>
        {t("users.password")}
        <input type="password" required minLength={12} autoComplete="new-password" value={form.password} onChange={set("password")} />
        <span className="small muted">{t("users.passwordHint")}</span>
      </label>
      <fieldset className="wide">
        <legend>{t("users.firstRole")}</legend>
        <label className="checkbox">
          <input type="checkbox" checked={withRole} onChange={(e) => setWithRole(e.target.checked)} /> {t("users.grantNow")}
        </label>
        {withRole && <div className="form-grid"><RolePicker options={options} orgId={orgId} value={role} onChange={setRole} /></div>}
      </fieldset>
      <div className="wide">
        <button type="submit" disabled={pending}>{pending ? t("users.saving") : t("users.create")}</button>{" "}
        <button type="button" className="secondary" onClick={onCancel}>{t("users.cancel")}</button>
      </div>
    </form>
  );
}

type Identity = { full_name: string; email: string; matricule: string; phone: string; department_id: string; preferred_locale: string };

function IdentityFields({ t, options, orgId, form, set }: {
  t: T; options: UserOptions; orgId: number; form: Identity; set: (k: keyof Identity) => (e: { target: { value: string } }) => void;
}) {
  return (
    <>
      <label>
        {t("users.fullName")}
        <input required minLength={3} maxLength={200} value={form.full_name} onChange={set("full_name")} />
      </label>
      <label>
        {t("users.email")}
        <input type="email" required maxLength={254} value={form.email} onChange={set("email")} />
      </label>
      <label>
        {t("users.matricule")}
        <input maxLength={50} value={form.matricule} onChange={set("matricule")} />
      </label>
      <label>
        {t("users.phone")}
        <input type="tel" maxLength={30} value={form.phone} onChange={set("phone")} />
      </label>
      <label>
        {t("users.department")}
        <select value={form.department_id} onChange={set("department_id")}>
          <option value="">{t("users.none")}</option>
          {options.departments.filter((d) => d.organization_id === orgId).map((d) => (
            <option key={d.id} value={d.id}>{d.code} – {d.name}</option>
          ))}
        </select>
      </label>
      <label>
        {t("users.language")}
        <select value={form.preferred_locale} onChange={set("preferred_locale")}>
          {options.locales.map((l) => (
            <option key={l} value={l}>{t(`users.locale.${l}`)}</option>
          ))}
        </select>
      </label>
    </>
  );
}

function UserEditor({ ctx, options, user, onClose, onSaved }: {
  ctx: SessionContext; options: UserOptions; user: AdminUser; onClose: () => void; onSaved: (u: AdminUser, message: string) => void;
}) {
  const t = useTranslations("Socle");
  const format = useFormatter();
  const [form, setForm] = useState<Identity>({
    full_name: user.full_name, email: user.email, matricule: user.matricule ?? "", phone: user.phone ?? "",
    department_id: user.department ? String(user.department.id) : "", preferred_locale: user.preferred_locale,
  });
  const [status, setStatus] = useState<UserStatus>(user.status);
  const [password, setPassword] = useState("");
  const [role, setRole] = useState<RoleInput>(defaultRole(options, user.organization.id));
  const [validTo, setValidTo] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);
  const self = user.id === ctx.user.id;
  const set = (k: keyof Identity) => (e: { target: { value: string } }) => setForm({ ...form, [k]: e.target.value });

  const run = async (action: () => Promise<AdminUser>, message: (u: AdminUser) => string) => {
    setPending(true);
    setError(null);
    try {
      const u = await action();
      onSaved(u, message(u));
      setPassword("");
    } catch (err) {
      setError(err instanceof ApiError ? err.userMessage : t("networkError"));
    } finally {
      setPending(false);
    }
  };

  const save = (e: FormEvent) => {
    e.preventDefault();
    const body: UserPatch = {
      full_name: form.full_name, email: form.email, matricule: form.matricule || null, phone: form.phone || null,
      department_id: form.department_id ? Number(form.department_id) : null, preferred_locale: form.preferred_locale as "fr" | "en",
      ...(status !== user.status ? { status } : {}), ...(password ? { password } : {}),
    };
    run(() => userApi.update(ctx, user.id, body), (u) => t("users.saved", { name: u.full_name }));
  };
  const grant = (e: FormEvent) => {
    e.preventDefault();
    run(() => userApi.grant(ctx, user.id, { ...role, valid_to: validTo || null }), (u) => t("users.granted", { name: u.full_name }));
  };
  const revoke = (id: number) =>
    run(async () => {
      await userApi.revoke(ctx, user.id, id);
      return { ...user, roles: user.roles.filter((r) => r.id !== id) };
    }, (u) => t("users.revoked", { name: u.full_name }));

  return (
    <section className="card">
      <h2>
        {user.full_name} <Badge>{user.organization.code}</Badge> <StatusBadges t={t} user={user} />
      </h2>
      <Alerts error={error} />
      <form className="form-grid" onSubmit={save}>
        <h3 className="wide">{t("users.identity")}</h3>
        <IdentityFields t={t} options={options} orgId={user.organization.id} form={form} set={set} />
        <label>
          {t("users.status")}
          <select value={status} disabled={self} onChange={(e) => setStatus(e.target.value as UserStatus)}>
            {options.statuses.map((s) => (
              <option key={s} value={s}>{t(`userStatus.${s}`)}</option>
            ))}
          </select>
          {self && <span className="small muted">{t("users.selfHint")}</span>}
          {!self && status !== "ACTIF" && status !== user.status && <span className="small muted">{t("users.statusHint")}</span>}
        </label>
        <label>
          {t("users.newPassword")}
          {user.must_change_password && <span className="small muted">{t("users.temporaryPasswordHint")}</span>}
          <input type="password" minLength={12} autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} placeholder={t("users.keepPassword")} />
        </label>
        <div className="wide">
          <button type="submit" disabled={pending}>{pending ? t("users.saving") : t("users.save")}</button>{" "}
          <button type="button" className="secondary" onClick={onClose}>{t("users.close")}</button>
        </div>
      </form>

      <h3>{t("users.roles")}</h3>
      {user.roles.length === 0 ? (
        <p className="muted small">{t("users.noRole")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("users.role")}</th>
                <th>{t("users.scope")}</th>
                <th>{t("users.validity")}</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {user.roles.map((r) => (
                <tr key={r.id}>
                  <td>{r.role.name} <span className="muted small">{r.role.code}</span></td>
                  <td>{scopeText(t, r.scope_type, r.scope_label)}</td>
                  <td className="small">
                    {r.valid_to
                      ? t("users.validUntil", { from: format.dateTime(new Date(`${r.valid_from}T00:00:00`), { dateStyle: "short" }), to: format.dateTime(new Date(`${r.valid_to}T00:00:00`), { dateStyle: "short" }) })
                      : t("users.validFrom", { from: format.dateTime(new Date(`${r.valid_from}T00:00:00`), { dateStyle: "short" }) })}
                    {!r.current && <> <Badge tone="warn">{t("users.notCurrent")}</Badge></>}
                  </td>
                  <td>
                    {r.editable ? (
                      <button type="button" className="secondary small" disabled={pending} onClick={() => revoke(r.id)}>
                        {t("users.revoke")}
                      </button>
                    ) : (
                      <span className="muted small">{t("users.readOnly")}</span>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <form className="form-grid" onSubmit={grant}>
        <h3 className="wide">{t("users.addRole")}</h3>
        <RolePicker options={options} orgId={user.organization.id} value={role} onChange={setRole} />
        <label>
          {t("users.validTo")}
          <input type="date" value={validTo} onChange={(e) => setValidTo(e.target.value)} />
        </label>
        <div className="wide">
          <button type="submit" disabled={pending}>{t("users.grant")}</button>
        </div>
      </form>
    </section>
  );
}
