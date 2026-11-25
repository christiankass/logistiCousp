"use client";

import { useTranslations } from "next-intl";
import { useCallback, useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { procurementApi, type Supplier, type SupplierInput } from "@/lib/procurement";
import { useSession } from "../useSession";
import { ProcurementNav } from "./ProcurementNav";

const empty: SupplierInput = { code: "", name: "", email: "", phone: "", rccm: "", id_nat: "", tax_number: "", address: "" };

/** Référentiel des fournisseurs : liste, création et modification (supplier.manage). */
export function SupplierList() {
  const t = useTranslations("Procurement");
  const ctx = useSession();
  const [q, setQ] = useState("");
  const [rows, setRows] = useState<Supplier[] | null>(null);
  const [canManage, setCanManage] = useState(false);
  const [editing, setEditing] = useState<{ id: number | null; form: SupplierInput } | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  const load = useCallback(() => {
    if (!ctx) return;
    procurementApi
      .suppliers(ctx, { q: q.trim() })
      .then((r) => {
        setRows(r.data);
        setCanManage(r.can.manage);
      })
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, q, t]);

  useEffect(() => {
    const timer = setTimeout(load, q ? 300 : 0);
    return () => clearTimeout(timer);
  }, [load, q]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  async function save() {
    if (!editing) return;
    setPending(true);
    setError(null);
    setNotice(null);
    const body = Object.fromEntries(Object.entries(editing.form).map(([k, v]) => [k, typeof v === "string" ? v.trim() || null : v]));
    try {
      const saved = editing.id === null
        ? await procurementApi.createSupplier(session, body)
        : await procurementApi.updateSupplier(session, editing.id, body);
      setNotice(t("suppliers.saved", { name: saved.name }));
      setEditing(null);
      load();
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    } finally {
      setPending(false);
    }
  }

  const field = (key: keyof SupplierInput, label: string, required = false, wide = false) => (
    <label className={wide ? "wide" : undefined}>
      {label}
      <input
        required={required}
        value={String(editing?.form[key] ?? "")}
        onChange={(e) => setEditing((ed) => (ed ? { ...ed, form: { ...ed.form, [key]: e.target.value } } : ed))}
      />
    </label>
  );

  return (
    <>
      <ProcurementNav user={session.user} current="suppliers" />
      <h1>{t("suppliers.title")}</h1>
      <p className="muted">{t("suppliers.intro")}</p>

      <div className="filters">
        <label>
          {t("list.search")}
          <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("suppliers.searchPlaceholder")} />
        </label>
        {canManage && !editing && (
          <button type="button" onClick={() => setEditing({ id: null, form: { ...empty } })}>
            {t("suppliers.new")}
          </button>
        )}
      </div>

      {notice && (
        <p className="form-ok" role="status">
          {notice}
        </p>
      )}
      {error && (
        <p role="alert" className="form-error">
          {error}
        </p>
      )}

      {editing && (
        <form
          className="card form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          <h2 className="wide">{editing.id === null ? t("suppliers.new") : t("suppliers.edit")}</h2>
          {field("code", t("suppliers.code"), true)}
          {field("name", t("suppliers.name"), true)}
          {field("email", t("suppliers.email"))}
          {field("phone", t("suppliers.phone"))}
          {field("rccm", t("suppliers.rccm"))}
          {field("id_nat", t("suppliers.idNat"))}
          {field("tax_number", t("suppliers.taxNumber"))}
          {field("address", t("suppliers.address"), false, true)}
          {editing.id !== null && (
            <label className="checkbox wide">
              <input
                type="checkbox"
                checked={editing.form.is_active !== false}
                onChange={(e) => setEditing((ed) => (ed ? { ...ed, form: { ...ed.form, is_active: e.target.checked } } : ed))}
              />
              {t("suppliers.active")}
            </label>
          )}
          <div className="actions wide">
            <button type="submit" disabled={pending}>
              {t("suppliers.save")}
            </button>
            <button type="button" className="secondary" onClick={() => setEditing(null)}>
              {t("quotes.cancel")}
            </button>
          </div>
        </form>
      )}

      {rows === null ? (
        <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("suppliers.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("suppliers.name")}</th>
                <th>{t("suppliers.contact")}</th>
                <th>{t("suppliers.rccm")}</th>
                {canManage && <th />}
              </tr>
            </thead>
            <tbody>
              {rows.map((s) => (
                <tr key={s.id}>
                  <td>
                    <strong>{s.name}</strong> {!s.is_active && <span className="badge danger">{t("suppliers.inactive")}</span>}
                    <div className="muted small">{s.code}</div>
                  </td>
                  <td>
                    {s.email ?? "—"}
                    {s.phone && <div className="muted small">{s.phone}</div>}
                  </td>
                  <td>{s.rccm ?? "—"}</td>
                  {canManage && (
                    <td>
                      <button type="button" className="secondary small" onClick={() => setEditing({ id: s.id, form: { ...s } })}>
                        {t("suppliers.edit")}
                      </button>
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}
