"use client";

import { useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { LICENSE_TYPES, itApi, type ItOptions, type LicenseDetail, type LicenseInput, type LicenseType } from "@/lib/it";
import { parseNumber } from "@/lib/procurement";
import { Alerts, Button, ButtonGroup, Checkbox, CheckField, Field, FormGrid, Input, PageTitle, Select, Textarea } from "../ui";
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

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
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
    <Field className={wide ? "col-span-full" : undefined}>
      {label}
      <Input type={type} required={required} value={form[key]} onChange={set(key)} />
    </Field>
  );

  return (
    <>
      <ItNav user={session.user} current="licenses" />
      <PageTitle>{existing ? t("licenseForm.editTitle", { number: existing.number }) : t("licenseForm.newTitle")}</PageTitle>
      <p className="text-muted">{t("licenseForm.intro")}</p>
      <Alerts error={error} />
      <FormGrid
        card
        onSubmit={(e) => {
          e.preventDefault();
          void save();
        }}
      >
        {id === undefined && orgs.length > 1 && (
          <Field>
            {t("licenseForm.organization")}
            <Select required value={form.organization_id} onChange={set("organization_id")}>
              {orgs.map((o) => (
                <option key={o.id} value={o.id}>
                  {o.code}
                </option>
              ))}
            </Select>
          </Field>
        )}
        {input("name", t("licenseForm.name"), "text", true, true)}
        {input("publisher", t("licenseForm.publisher"))}
        {input("version", t("licenseForm.version"))}
        <Field>
          {t("licenseForm.type")}
          <Select value={form.license_type} onChange={set("license_type")}>
            {LICENSE_TYPES.map((x) => (
              <option key={x} value={x}>
                {t(`licenseType.${x}`)}
              </option>
            ))}
          </Select>
        </Field>
        {input("seats", t("licenseForm.seats"), "number")}
        {input("valid_from", t("licenseForm.validFrom"), "date")}
        {input("valid_to", t("licenseForm.validTo"), "date")}
        <Field className="col-span-full">
          {t("licenseForm.key")}
          <Input value={form.license_key} onChange={set("license_key")} autoComplete="off" />
          <span className="text-sm text-muted">{t("licenseForm.keyHint")}</span>
        </Field>
        <Field>
          {t("licenseForm.supplier")}
          <Select value={form.supplier_id} onChange={set("supplier_id")}>
            <option value="">{t("form.none")}</option>
            {options?.suppliers.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </Select>
        </Field>
        <Field>
          {t("form.purchaseOrder")}
          <Select value={form.purchase_order_id} onChange={set("purchase_order_id")}>
            <option value="">{t("form.noPurchaseOrder")}</option>
            {orders.map((p) => (
              <option key={p.id} value={p.id}>
                {p.number} – {p.supplier}
              </option>
            ))}
          </Select>
        </Field>
        {input("cost", t("licenseForm.cost"))}
        <Field>
          {t("form.currency")}
          <Select value={form.currency} onChange={set("currency")}>
            {(options?.currencies ?? ["USD"]).map((c) => (
              <option key={c}>{c}</option>
            ))}
          </Select>
        </Field>
        {id !== undefined && (
          <CheckField>
            <Checkbox checked={form.is_active} onChange={(e) => setForm((f) => ({ ...f, is_active: e.target.checked }))} />{" "}
            {t("licenseForm.active")}
          </CheckField>
        )}
        <Field className="col-span-full">
          {t("form.notes")}
          <Textarea rows={2} value={form.notes} onChange={set("notes")} />
        </Field>
        <ButtonGroup className="col-span-full">
          <Button type="submit" disabled={pending}>
            {t("form.save")}
          </Button>
          <Button type="button" variant="secondary" onClick={() => router.push(id ? `/it/licenses/${id}` : "/it/licenses")}>
            {t("form.cancel")}
          </Button>
        </ButtonGroup>
      </FormGrid>
    </>
  );
}
