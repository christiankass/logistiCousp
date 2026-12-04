"use client";

import { useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { useRouter } from "@/i18n/navigation";
import { ASSET_CONDITIONS, assetsApi, type AssetCondition, type AssetDetail, type AssetInput, type AssetOptions } from "@/lib/assets";
import { ApiError } from "@/lib/auth";
import { parseNumber } from "@/lib/procurement";
import { Alerts } from "../common/ui";
import { useSession } from "../useSession";
import { AssetNav } from "./AssetNav";

type Form = Record<
  "site_id" | "category_id" | "designation" | "brand" | "model" | "serial_number" | "acquisition_date" | "commissioning_date"
  | "warranty_end" | "acquisition_value" | "currency" | "funding_source" | "department_id" | "location_detail" | "useful_life_months",
  string
> & { condition: AssetCondition };

const blank: Form = {
  site_id: "", category_id: "", designation: "", brand: "", model: "", serial_number: "", acquisition_date: "", commissioning_date: "",
  warranty_end: "", acquisition_value: "", currency: "USD", funding_source: "", department_id: "", location_detail: "", useful_life_months: "",
  condition: "BON",
};

function fromDetail(d: AssetDetail): Form {
  const s = (v: string | number | null) => (v === null ? "" : String(v));
  return {
    site_id: String(d.site.id), category_id: String(d.category.id), designation: d.designation, brand: s(d.brand), model: s(d.model),
    serial_number: s(d.serial_number), acquisition_date: s(d.acquisition_date), commissioning_date: s(d.commissioning_date),
    warranty_end: s(d.warranty_end), acquisition_value: s(d.acquisition_value), currency: d.currency, funding_source: s(d.funding_source),
    department_id: d.department ? String(d.department.id) : "", location_detail: s(d.location_detail),
    useful_life_months: s(d.useful_life_months), condition: d.condition,
  };
}

/** Enregistrement ou modification d'un équipement. */
export function AssetForm({ id }: { id?: number }) {
  const t = useTranslations("Assets");
  const ctx = useSession();
  const router = useRouter();
  const [options, setOptions] = useState<AssetOptions | null>(null);
  const [existing, setExisting] = useState<AssetDetail | null>(null);
  const [form, setForm] = useState<Form>(blank);
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    assetsApi.options(ctx).then(setOptions).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    if (id !== undefined) {
      assetsApi
        .get(ctx, id)
        .then((d) => {
          setExisting(d);
          setForm(fromDetail(d));
        })
        .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }
  }, [ctx, id, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;
  const sites = options?.sites.filter((s) => s.manage) ?? [];
  const orgId = sites.find((s) => String(s.id) === form.site_id)?.organization_id ?? existing?.organization.id;
  const departments = options?.departments.filter((d) => d.organization_id === orgId) ?? [];
  const set = (key: keyof Form) => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }));

  async function save() {
    setPending(true);
    setError(null);
    const text = (v: string) => v.trim() || null;
    const body: AssetInput = {
      designation: form.designation.trim(), brand: text(form.brand), model: text(form.model), serial_number: text(form.serial_number),
      acquisition_date: text(form.acquisition_date), commissioning_date: text(form.commissioning_date), warranty_end: text(form.warranty_end),
      acquisition_value: form.acquisition_value.trim() ? parseNumber(form.acquisition_value) : null, currency: form.currency,
      funding_source: text(form.funding_source), condition: form.condition,
      department_id: form.department_id ? Number(form.department_id) : null, location_detail: text(form.location_detail),
      useful_life_months: form.useful_life_months.trim() ? Number(form.useful_life_months) : null,
    };
    try {
      const saved = id === undefined
        ? await assetsApi.create(session, { ...body, site_id: Number(form.site_id), category_id: Number(form.category_id) })
        : await assetsApi.update(session, id, body);
      router.push(`/assets/${saved.id}`);
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
      setPending(false);
    }
  }

  const input = (key: keyof Form, label: string, type = "text", required = false, wide = false) => (
    <label className={wide ? "wide" : undefined}>
      {label}
      <input type={type} required={required} value={form[key]} onChange={set(key)} />
    </label>
  );

  return (
    <>
      <AssetNav user={session.user} current={id === undefined ? "new" : null} />
      <h1>{existing ? t("form.editTitle", { number: existing.inventory_number }) : t("form.newTitle")}</h1>
      <p className="muted">{t("form.intro")}</p>
      <Alerts error={error} />
      {options && id === undefined && sites.length === 0 ? (
        <p className="muted">{t("form.noSite")}</p>
      ) : (
        <form
          className="card form-grid"
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          {id === undefined && (
            <>
              <label>
                {t("form.site")}
                <select required value={form.site_id} onChange={set("site_id")}>
                  <option value="">{t("form.choose")}</option>
                  {sites.map((s) => (
                    <option key={s.id} value={s.id}>
                      {s.code} – {s.name}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                {t("form.category")}
                <select required value={form.category_id} onChange={set("category_id")}>
                  <option value="">{t("form.choose")}</option>
                  {options?.categories.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </label>
            </>
          )}
          {input("designation", t("form.designation"), "text", true, true)}
          {input("brand", t("form.brand"))}
          {input("model", t("form.model"))}
          {input("serial_number", t("form.serial"))}
          <label>
            {t("form.condition")}
            <select value={form.condition} onChange={set("condition")}>
              {ASSET_CONDITIONS.map((c) => (
                <option key={c} value={c}>
                  {t(`condition.${c}`)}
                </option>
              ))}
            </select>
          </label>
          {input("acquisition_date", t("form.acquisitionDate"), "date")}
          {input("acquisition_value", t("form.acquisitionValue"), "text")}
          <label>
            {t("form.currency")}
            <select value={form.currency} onChange={set("currency")}>
              {(options?.currencies ?? ["USD"]).map((c) => (
                <option key={c}>{c}</option>
              ))}
            </select>
          </label>
          {input("funding_source", t("form.funding"))}
          {input("commissioning_date", t("form.commissioning"), "date")}
          {input("warranty_end", t("form.warranty"), "date")}
          {input("useful_life_months", t("form.usefulLife"), "number")}
          <label>
            {t("form.department")}
            <select value={form.department_id} onChange={set("department_id")}>
              <option value="">{t("form.noDepartment")}</option>
              {departments.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.code} – {d.name}
                </option>
              ))}
            </select>
          </label>
          {input("location_detail", t("form.location"), "text", false, true)}
          <div className="actions wide">
            <button type="submit" disabled={pending}>
              {t("form.save")}
            </button>
            <button type="button" className="secondary" onClick={() => router.push(id ? `/assets/${id}` : "/assets")}>
              {t("form.cancel")}
            </button>
          </div>
        </form>
      )}
    </>
  );
}
