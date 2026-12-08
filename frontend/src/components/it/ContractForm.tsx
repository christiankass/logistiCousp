"use client";

import { useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { CONTRACT_TYPES, itApi, type ContractDetail, type ContractInput, type ContractType, type ItOptions } from "@/lib/it";
import { parseNumber } from "@/lib/procurement";
import { Alerts } from "../common/ui";
import { useSession } from "../useSession";
import { ItNav } from "./ItNav";

type Text = "organization_id" | "title" | "supplier_id" | "supplier_reference" | "start_date" | "end_date" | "service_level" | "support_contact" | "cost" | "currency" | "purchase_order_id" | "notes";
type Form = Record<Text, string> & { contract_type: ContractType; is_active: boolean; asset_ids: number[] };

const blank: Form = {
  organization_id: "", title: "", supplier_id: "", supplier_reference: "", start_date: "", end_date: "", service_level: "", support_contact: "",
  cost: "", currency: "USD", purchase_order_id: "", notes: "", contract_type: "SUPPORT", is_active: true, asset_ids: [],
};

/** Enregistrement ou modification d'un contrat, avec le matériel couvert. */
export function ContractForm({ id }: { id?: number }) {
  const t = useTranslations("It");
  const ctx = useSession();
  const router = useRouter();
  const [options, setOptions] = useState<ItOptions | null>(null);
  const [existing, setExisting] = useState<ContractDetail | null>(null);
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
        .getContract(ctx, id)
        .then((d) => {
          setExisting(d);
          const s = (v: string | number | null) => (v === null ? "" : String(v));
          setForm({
            organization_id: String(d.organization.id), title: d.title, supplier_id: d.supplier ? String(d.supplier.id) : "",
            supplier_reference: s(d.supplier_reference), start_date: d.start_date, end_date: d.end_date, service_level: s(d.service_level),
            support_contact: s(d.support_contact), cost: s(d.cost), currency: d.currency,
            purchase_order_id: d.purchase_order ? String(d.purchase_order.id) : "", notes: s(d.notes), contract_type: d.contract_type,
            is_active: d.is_active, asset_ids: d.assets.map((a) => a.id),
          });
        })
        .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }
  }, [ctx, id, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;
  const orgs = options?.organizations.filter((o) => o.manage) ?? [];
  const orders = options?.purchase_orders.filter((p) => String(p.organization_id) === form.organization_id) ?? [];
  const equipment = options?.equipment.filter((e) => String(e.organization_id) === form.organization_id) ?? [];
  const set = (key: Text | "contract_type") => (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value }));
  const toggle = (assetId: number) =>
    setForm((f) => ({ ...f, asset_ids: f.asset_ids.includes(assetId) ? f.asset_ids.filter((x) => x !== assetId) : [...f.asset_ids, assetId] }));

  async function save() {
    setPending(true);
    setError(null);
    const text = (v: string) => v.trim() || null;
    const body: ContractInput = {
      title: form.title.trim(), contract_type: form.contract_type, supplier_id: form.supplier_id ? Number(form.supplier_id) : null,
      supplier_reference: text(form.supplier_reference), start_date: form.start_date, end_date: form.end_date,
      service_level: text(form.service_level), support_contact: text(form.support_contact),
      cost: form.cost.trim() ? parseNumber(form.cost) : null, currency: form.currency,
      purchase_order_id: form.purchase_order_id ? Number(form.purchase_order_id) : null, notes: text(form.notes),
      is_active: form.is_active, asset_ids: form.asset_ids,
    };
    try {
      const saved = id === undefined
        ? await itApi.createContract(session, { ...body, organization_id: Number(form.organization_id) })
        : await itApi.updateContract(session, id, body);
      router.push(`/it/contracts/${saved.id}`);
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
      <ItNav user={session.user} current="contracts" />
      <h1>{existing ? t("contractForm.editTitle", { number: existing.number }) : t("contractForm.newTitle")}</h1>
      <p className="muted">{t("contractForm.intro")}</p>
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
            <select required value={form.organization_id} onChange={(e) => setForm((f) => ({ ...f, organization_id: e.target.value, asset_ids: [] }))}>
              {orgs.map((o) => (
                <option key={o.id} value={o.id}>
                  {o.code}
                </option>
              ))}
            </select>
          </label>
        )}
        {input("title", t("contractForm.title"), "text", true, true)}
        <label>
          {t("contracts.type")}
          <select value={form.contract_type} onChange={set("contract_type")}>
            {CONTRACT_TYPES.map((x) => (
              <option key={x} value={x}>
                {t(`contractType.${x}`)}
              </option>
            ))}
          </select>
        </label>
        <label>
          {t("contracts.supplier")}
          <select value={form.supplier_id} onChange={set("supplier_id")}>
            <option value="">{t("form.none")}</option>
            {options?.suppliers.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </select>
        </label>
        {input("supplier_reference", t("contractForm.reference"))}
        {input("start_date", t("contractForm.start"), "date", true)}
        {input("end_date", t("contractForm.end"), "date", true)}
        {input("service_level", t("contractForm.serviceLevel"), "text", false, true)}
        {input("support_contact", t("contractForm.contact"))}
        {input("cost", t("contractForm.cost"))}
        <label>
          {t("form.currency")}
          <select value={form.currency} onChange={set("currency")}>
            {(options?.currencies ?? ["USD"]).map((c) => (
              <option key={c}>{c}</option>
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
        {id !== undefined && (
          <label className="checkbox">
            <input type="checkbox" checked={form.is_active} onChange={(e) => setForm((f) => ({ ...f, is_active: e.target.checked }))} />{" "}
            {t("contractForm.active")}
          </label>
        )}
        <fieldset className="wide">
          <legend>{t("contractForm.covered", { n: form.asset_ids.length })}</legend>
          {equipment.length === 0 ? (
            <p className="muted small">{t("equipment.empty")}</p>
          ) : (
            <div className="checklist">
              {equipment.map((e) => (
                <label key={e.id} className="checkbox">
                  <input type="checkbox" checked={form.asset_ids.includes(e.id)} onChange={() => toggle(e.id)} /> {e.hostname ?? e.inventory_number} –{" "}
                  {e.designation} <span className="muted small">({t(`type.${e.it_type}`)})</span>
                </label>
              ))}
            </div>
          )}
        </fieldset>
        <label className="wide">
          {t("form.notes")}
          <textarea rows={2} value={form.notes} onChange={set("notes")} />
        </label>
        <div className="actions wide">
          <button type="submit" disabled={pending}>
            {t("form.save")}
          </button>
          <button type="button" className="secondary" onClick={() => router.push(id ? `/it/contracts/${id}` : "/it/contracts")}>
            {t("form.cancel")}
          </button>
        </div>
      </form>
    </>
  );
}
