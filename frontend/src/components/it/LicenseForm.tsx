"use client";

import { useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { LICENSE_TYPES, itApi, type ItOptions, type LicenseDetail, type LicenseInput, type LicenseType } from "@/lib/it";
import { parseNumber } from "@/lib/procurement";
import { Alerts } from "../common/ui";
import { useSession } from "../useSession";
import { ItNav } from "./ItNav";

type Text = "organization_id" | "name" | "publisher" | "version" | "license_key" | "seats" | "valid_from" | "valid_to" | "supplier_id" | "purchase_order_id" | "cost" | "currency" | "notes";
type Form = Record<Text, string> & { license_type: LicenseType; is_active: boolean };

const blank: Form = {
  organization_id: "", name: "", publisher: "", version: "", license_key: "", seats: "", valid_from: "", valid_to: "", supplier_id: "",
  purchase_order_id: "", cost: "", currency: "USD", notes: "", license_type: "ABONNEMENT", is_active: true,
};

/** Enregistrement ou modification d'une licence logicielle. */
export function LicenseForm({ id }: { id?: number }) {
  const t = useTranslations("It");
  const ctx = useSession();
  const router = useRouter();
  const [options, setOptions] = useState<ItOptions | null>(null);
  const [existing, setExisting] = useState<LicenseDetail | null>(null);
  const [form, setForm] = useState<Form>(blank);
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    itApi
      .options(ctx)
      .then((o) => {
        setOptions(o);
        const orgs = o.organizations.filter((x) => x.manage);
        setForm((f) => ({ ...f, organization_id: f.organization_id || (orgs.length >= 1 ? String(orgs[0].id) : "") }));
      })
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    if (id !== undefined) {
      itApi
        .getLicense(ctx, id)
        .then((d) => {
          setExisting(d);
          const s = (v: string | number | null) => (v === null ? "" : String(v));
          setForm({
            organization_id: String(d.organization.id), name: d.name, publisher: s(d.publisher), version: s(d.version), license_key: s(d.license_key),
            seats: s(d.seats), valid_from: s(d.valid_from), valid_to: s(d.valid_to), supplier_id: d.supplier ? String(d.supplier.id) : "",
            purchase_order_id: d.purchase_order ? String(d.purchase_order.id) : "", cost: s(d.cost), currency: d.currency, notes: s(d.notes),
            license_type: d.license_type, is_active: d.is_active,
          });
        })
        .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }
  }, [ctx, id, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;
  const orgs = options?.organizations.filter((o) => o.manage) ?? [];
  const orders = options?.purchase_orders.filter((p) => String(p.organization_id) === form.organization_id) ?? [];
  const set = (key: Text | "license_type") => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }));

  async function save() {
    setPending(true);
    setError(null);
    const text = (v: string) => v.trim() || null;
    const body: LicenseInput = {
      name: form.name.trim(), publisher: text(form.publisher), version: text(form.version), license_type: form.license_type,
      license_key: text(form.license_key), seats: form.seats.trim() ? Number(form.seats) : null, valid_from: text(form.valid_from),
      valid_to: text(form.valid_to), supplier_id: form.supplier_id ? Number(form.supplier_id) : null,
      purchase_order_id: form.purchase_order_id ? Number(form.purchase_order_id) : null,
      cost: form.cost.trim() ? parseNumber(form.cost) : null, currency: form.currency, notes: text(form.notes), is_active: form.is_active,
    };
    try {
      const saved = id === undefined
        ? await itApi.createLicense(session, { ...body, organization_id: Number(form.organization_id) })
        : await itApi.updateLicense(session, id, body);
      router.push(`/it/licenses/${saved.id}`);
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
      setPending(false);
    }
  }

  const input = (key: Text, label: string, type = "text", required = false, wide = false) => (
    <label className={wide ? "wide" : undefined}>
      {label}
      <input type={type} required={required} value={form[key]} onChange={set(key)} />
    </label>
  );

  return (
    <>
      <ItNav user={session.user} current="licenses" />
      <h1>{existing ? t("licenseForm.editTitle", { number: existing.number }) : t("licenseForm.newTitle")}</h1>
      <p className="muted">{t("licenseForm.intro")}</p>
      <Alerts error={error} />
      <form
        className="card form-grid"
        onSubmit={(e) => {
          e.preventDefault();
          void save();
        }}
      >
        {id === undefined && orgs.length > 1 && (
          <label>
            {t("licenseForm.organization")}
            <select required value={form.organization_id} onChange={set("organization_id")}>
              {orgs.map((o) => (
                <option key={o.id} value={o.id}>
                  {o.code}
                </option>
              ))}
            </select>
          </label>
        )}
        {input("name", t("licenseForm.name"), "text", true, true)}
        {input("publisher", t("licenseForm.publisher"))}
        {input("version", t("licenseForm.version"))}
        <label>
          {t("licenseForm.type")}
          <select value={form.license_type} onChange={set("license_type")}>
            {LICENSE_TYPES.map((x) => (
              <option key={x} value={x}>
                {t(`licenseType.${x}`)}
              </option>
            ))}
          </select>
        </label>
        {input("seats", t("licenseForm.seats"), "number")}
        {input("valid_from", t("licenseForm.validFrom"), "date")}
        {input("valid_to", t("licenseForm.validTo"), "date")}
        <label className="wide">
          {t("licenseForm.key")}
          <input value={form.license_key} onChange={set("license_key")} autoComplete="off" />
          <span className="muted small">{t("licenseForm.keyHint")}</span>
        </label>
        <label>
          {t("licenseForm.supplier")}
          <select value={form.supplier_id} onChange={set("supplier_id")}>
            <option value="">{t("form.none")}</option>
            {options?.suppliers.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </select>
        </label>
        <label>
          {t("form.purchaseOrder")}
          <select value={form.purchase_order_id} onChange={set("purchase_order_id")}>
            <option value="">{t("form.noPurchaseOrder")}</option>
            {orders.map((p) => (
              <option key={p.id} value={p.id}>
                {p.number} – {p.supplier}
              </option>
            ))}
          </select>
        </label>
        {input("cost", t("licenseForm.cost"))}
        <label>
          {t("form.currency")}
          <select value={form.currency} onChange={set("currency")}>
            {(options?.currencies ?? ["USD"]).map((c) => (
              <option key={c}>{c}</option>
            ))}
          </select>
        </label>
        {id !== undefined && (
          <label className="checkbox">
            <input type="checkbox" checked={form.is_active} onChange={(e) => setForm((f) => ({ ...f, is_active: e.target.checked }))} />{" "}
            {t("licenseForm.active")}
          </label>
        )}
        <label className="wide">
          {t("form.notes")}
          <textarea rows={2} value={form.notes} onChange={set("notes")} />
        </label>
        <div className="actions wide">
          <button type="submit" disabled={pending}>
            {t("form.save")}
          </button>
          <button type="button" className="secondary" onClick={() => router.push(id ? `/it/licenses/${id}` : "/it/licenses")}>
            {t("form.cancel")}
          </button>
        </div>
      </form>
    </>
  );
}
