"use client";

import { useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { useRouter } from "@/i18n/navigation";
import { ASSET_CONDITIONS, type AssetCondition } from "@/lib/assets";
import { ApiError } from "@/lib/auth";
import { CRITICALITIES, IT_TYPES, itApi, type Criticality, type EquipmentDetail, type EquipmentInput, type ItOptions, type ItType } from "@/lib/it";
import { parseNumber } from "@/lib/procurement";
import { Alerts, Button, ButtonGroup, Field, FormGrid, Input, PageTitle, SectionTitle, Select, Textarea } from "../ui";
import { useSession } from "../useSession";
import { ItNav } from "./ItNav";

type Text =
  | "site_id" | "category_id" | "designation" | "brand" | "model" | "serial_number" | "acquisition_date" | "warranty_end" | "acquisition_value"
  | "currency" | "funding_source" | "department_id" | "location_detail" | "hostname" | "ip_address" | "mac_address" | "operating_system"
  | "processor" | "ram_gb" | "storage_gb" | "rack_location" | "purchase_order_id" | "notes";
type Form = Record<Text, string> & { it_type: ItType; criticality: Criticality; condition: AssetCondition };

const blank: Form = {
  site_id: "", category_id: "", designation: "", brand: "", model: "", serial_number: "", acquisition_date: "", warranty_end: "",
  acquisition_value: "", currency: "USD", funding_source: "", department_id: "", location_detail: "", hostname: "", ip_address: "",
  mac_address: "", operating_system: "", processor: "", ram_gb: "", storage_gb: "", rack_location: "", purchase_order_id: "", notes: "",
  it_type: "PORTABLE", criticality: "NORMALE", condition: "NEUF",
};

function fromDetail(d: EquipmentDetail): Form {
  const s = (v: string | number | null) => (v === null ? "" : String(v));
  return {
    site_id: String(d.site.id), category_id: String(d.category.id), designation: d.designation, brand: s(d.brand), model: s(d.model),
    serial_number: s(d.serial_number), acquisition_date: s(d.acquisition_date), warranty_end: s(d.warranty_end),
    acquisition_value: s(d.acquisition_value), currency: d.currency, funding_source: s(d.funding_source),
    department_id: d.department ? String(d.department.id) : "", location_detail: s(d.location_detail), hostname: s(d.hostname),
    ip_address: s(d.ip_address), mac_address: s(d.mac_address), operating_system: s(d.operating_system), processor: s(d.processor),
    ram_gb: s(d.ram_gb), storage_gb: s(d.storage_gb), rack_location: s(d.rack_location),
    purchase_order_id: d.purchase_order ? String(d.purchase_order.id) : "", notes: s(d.notes),
    it_type: d.it_type, criticality: d.criticality, condition: d.condition,
  };
}

/** Enregistrement ou modification du matériel informatique (fiche patrimoine + fiche technique). */
export function EquipmentForm({ id }: { id?: number }) {
  const t = useTranslations("It");
  const ta = useTranslations("Assets");
  const ctx = useSession();
  const router = useRouter();
  const [options, setOptions] = useState<ItOptions | null>(null);
  const [existing, setExisting] = useState<EquipmentDetail | null>(null);
  const [form, setForm] = useState<Form>(blank);
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    itApi
      .options(ctx)
      .then((o) => {
        setOptions(o);
        // Catégorie « matériel informatique » proposée par défaut.
        const info = o.categories.find((c) => c.code.includes("INFO"));
        const site = o.sites.filter((s) => s.manage);
        setForm((f) => ({
          ...f,
          category_id: f.category_id || (info ? String(info.id) : ""),
          site_id: f.site_id || (site.length === 1 ? String(site[0].id) : ""),
        }));
      })
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    if (id !== undefined) {
      itApi
        .getEquipment(ctx, id)
        .then((d) => {
          setExisting(d);
          setForm(fromDetail(d));
        })
        .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }
  }, [ctx, id, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;
  const sites = options?.sites.filter((s) => s.manage) ?? [];
  const orgId = sites.find((s) => String(s.id) === form.site_id)?.organization_id ?? existing?.organization.id;
  const departments = options?.departments.filter((d) => d.organization_id === orgId) ?? [];
  const orders = options?.purchase_orders.filter((p) => p.organization_id === orgId) ?? [];
  const set = (key: keyof Form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }));

  async function save() {
    setPending(true);
    setError(null);
    const text = (v: string) => v.trim() || null;
    const num = (v: string) => (v.trim() ? parseNumber(v) : null);
    const body: EquipmentInput = {
      it_type: form.it_type, designation: form.designation.trim(), brand: text(form.brand), model: text(form.model),
      serial_number: text(form.serial_number), acquisition_date: text(form.acquisition_date), warranty_end: text(form.warranty_end),
      acquisition_value: num(form.acquisition_value), currency: form.currency, funding_source: text(form.funding_source),
      condition: form.condition, department_id: form.department_id ? Number(form.department_id) : null, location_detail: text(form.location_detail),
      hostname: text(form.hostname), ip_address: text(form.ip_address), mac_address: text(form.mac_address),
      operating_system: text(form.operating_system), processor: text(form.processor), ram_gb: num(form.ram_gb), storage_gb: num(form.storage_gb),
      rack_location: text(form.rack_location), criticality: form.criticality,
      purchase_order_id: form.purchase_order_id ? Number(form.purchase_order_id) : null, notes: text(form.notes),
    };
    try {
      const saved = id === undefined
        ? await itApi.createEquipment(session, { ...body, site_id: Number(form.site_id), category_id: Number(form.category_id) })
        : await itApi.updateEquipment(session, id, body);
      router.push(`/it/equipment/${saved.id}`);
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
      setPending(false);
    }
  }

  const input = (key: Text, label: string, type = "text", required = false, wide = false, placeholder?: string) => (
    <Field className={wide ? "col-span-full" : undefined}>
      {label}
      <Input type={type} required={required} value={form[key]} onChange={set(key)} placeholder={placeholder} />
    </Field>
  );

  return (
    <>
      <ItNav user={session.user} current={id === undefined ? "new" : null} />
      <PageTitle>{existing ? t("form.editTitle", { number: existing.inventory_number }) : t("form.newTitle")}</PageTitle>
      <p className="text-muted">{t("form.intro")}</p>
      <Alerts error={error} />
      {options && id === undefined && sites.length === 0 ? (
        <p className="text-muted">{t("form.noSite")}</p>
      ) : (
        <FormGrid
          card
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          <SectionTitle className="col-span-full">{t("form.identification")}</SectionTitle>
          <Field>
            {t("form.type")}
            <Select value={form.it_type} onChange={set("it_type")}>
              {IT_TYPES.map((x) => (
                <option key={x} value={x}>
                  {t(`type.${x}`)}
                </option>
              ))}
            </Select>
          </Field>
          {id === undefined && (
            <>
              <Field>
                {t("form.site")}
                <Select required value={form.site_id} onChange={set("site_id")}>
                  <option value="">{t("form.choose")}</option>
                  {sites.map((s) => (
                    <option key={s.id} value={s.id}>
                      {s.code} – {s.name}
                    </option>
                  ))}
                </Select>
              </Field>
              <Field>
                {t("form.category")}
                <Select required value={form.category_id} onChange={set("category_id")}>
                  <option value="">{t("form.choose")}</option>
                  {options?.categories.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </Select>
              </Field>
            </>
          )}
          {input("designation", t("form.designation"), "text", true, true)}
          {input("brand", t("form.brand"))}
          {input("model", t("form.model"))}
          {input("serial_number", t("form.serial"))}
          <Field>
            {t("form.criticality")}
            <Select value={form.criticality} onChange={set("criticality")}>
              {CRITICALITIES.map((x) => (
                <option key={x} value={x}>
                  {t(`criticality.${x}`)}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("form.condition")}
            <Select value={form.condition} onChange={set("condition")}>
              {ASSET_CONDITIONS.map((c) => (
                <option key={c} value={c}>
                  {ta(`condition.${c}`)}
                </option>
              ))}
            </Select>
          </Field>

          <SectionTitle className="col-span-full">{t("form.technical")}</SectionTitle>
          {input("hostname", t("form.hostname"), "text", false, false, "insp-srv-01")}
          {input("ip_address", t("form.ip"), "text", false, false, "10.10.1.10")}
          {input("mac_address", t("form.mac"), "text", false, false, "AA:BB:CC:00:11:22")}
          {input("operating_system", t("form.os"))}
          {input("processor", t("form.cpu"))}
          {input("ram_gb", t("form.ram"), "text")}
          {input("storage_gb", t("form.storage"), "text")}
          {input("rack_location", t("form.rack"))}

          <SectionTitle className="col-span-full">{t("form.acquisition")}</SectionTitle>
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
          {input("acquisition_date", t("form.acquisitionDate"), "date")}
          {input("acquisition_value", t("form.acquisitionValue"))}
          <Field>
            {t("form.currency")}
            <Select value={form.currency} onChange={set("currency")}>
              {(options?.currencies ?? ["USD"]).map((c) => (
                <option key={c}>{c}</option>
              ))}
            </Select>
          </Field>
          {input("funding_source", t("form.funding"))}
          {input("warranty_end", t("form.warranty"), "date")}

          <SectionTitle className="col-span-full">{t("form.placement")}</SectionTitle>
          <Field>
            {t("form.department")}
            <Select value={form.department_id} onChange={set("department_id")}>
              <option value="">{t("form.noDepartment")}</option>
              {departments.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.code} – {d.name}
                </option>
              ))}
            </Select>
          </Field>
          {input("location_detail", t("form.location"), "text", false, true)}
          <Field className="col-span-full">
            {t("form.notes")}
            <Textarea rows={3} value={form.notes} onChange={set("notes")} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending}>
              {t("form.save")}
            </Button>
            <Button type="button" variant="secondary" onClick={() => router.push(id ? `/it/equipment/${id}` : "/it/equipment")}>
              {t("form.cancel")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
    </>
  );
}
