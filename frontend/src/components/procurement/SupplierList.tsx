"use client";

import { useTranslations } from "next-intl";
import { useCallback, useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { procurementApi, type Supplier, type SupplierInput } from "@/lib/procurement";
import {
  Alert,
  Badge,
  Button,
  ButtonGroup,
  Checkbox,
  CheckField,
  Field,
  FilterBar,
  FormGrid,
  Input,
  PageTitle,
  SectionTitle,
  Table,
  Td,
  Th,
  Tr,
} from "../ui";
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

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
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
    <Field className={wide ? "col-span-full" : undefined}>
      {label}
      <Input
        required={required}
        value={String(editing?.form[key] ?? "")}
        onChange={(e) => setEditing((ed) => (ed ? { ...ed, form: { ...ed.form, [key]: e.target.value } } : ed))}
      />
    </Field>
  );

  return (
    <>
      <ProcurementNav user={session.user} current="suppliers" />
      <PageTitle>{t("suppliers.title")}</PageTitle>
      <p className="text-muted">{t("suppliers.intro")}</p>

      <FilterBar>
        <Field>
          {t("list.search")}
          <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("suppliers.searchPlaceholder")} />
        </Field>
        {canManage && !editing && (
          <Button type="button" onClick={() => setEditing({ id: null, form: { ...empty } })}>
            {t("suppliers.new")}
          </Button>
        )}
      </FilterBar>

      {notice && (
        <Alert tone="success" role="status">
          {notice}
        </Alert>
      )}
      {error && (
        <Alert role="alert" tone="danger">
          {error}
        </Alert>
      )}

      {editing && (
        <FormGrid
          card
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          <SectionTitle className="col-span-full">{editing.id === null ? t("suppliers.new") : t("suppliers.edit")}</SectionTitle>
          {field("code", t("suppliers.code"), true)}
          {field("name", t("suppliers.name"), true)}
          {field("email", t("suppliers.email"))}
          {field("phone", t("suppliers.phone"))}
          {field("rccm", t("suppliers.rccm"))}
          {field("id_nat", t("suppliers.idNat"))}
          {field("tax_number", t("suppliers.taxNumber"))}
          {field("address", t("suppliers.address"), false, true)}
          {editing.id !== null && (
            <CheckField className="col-span-full">
              <Checkbox
                checked={editing.form.is_active !== false}
                onChange={(e) => setEditing((ed) => (ed ? { ...ed, form: { ...ed.form, is_active: e.target.checked } } : ed))}
              />
              {t("suppliers.active")}
            </CheckField>
          )}
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending}>
              {t("suppliers.save")}
            </Button>
            <Button type="button" variant="secondary" onClick={() => setEditing(null)}>
              {t("quotes.cancel")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}

      {rows === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("suppliers.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("suppliers.name")}</Th>
              <Th>{t("suppliers.contact")}</Th>
              <Th>{t("suppliers.rccm")}</Th>
              {canManage && <Th />}
            </Tr>
          </thead>
          <tbody>
            {rows.map((s) => (
              <Tr key={s.id}>
                <Td>
                  <strong>{s.name}</strong> {!s.is_active && <Badge tone="danger">{t("suppliers.inactive")}</Badge>}
                  <div className="text-xs text-muted">{s.code}</div>
                </Td>
                <Td>
                  {s.email ?? "—"}
                  {s.phone && <div className="text-xs text-muted">{s.phone}</div>}
                </Td>
                <Td>{s.rccm ?? "—"}</Td>
                {canManage && (
                  <Td>
                    <Button type="button" variant="secondary" size="sm" onClick={() => setEditing({ id: s.id, form: { ...s } })}>
                      {t("suppliers.edit")}
                    </Button>
                  </Td>
                )}
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
    </>
  );
}
