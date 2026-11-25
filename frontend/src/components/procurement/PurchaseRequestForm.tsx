"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import {
  parseNumber,
  procurementApi,
  type PurchaseOptions,
  type PurchaseRequestDetail,
  type PurchaseRequestInput,
} from "@/lib/procurement";
import { stockApi, type Product } from "@/lib/stock";
import { useSession } from "../useSession";
import { ProcurementNav } from "./ProcurementNav";

type Line = { key: number; product_id: number | ""; qty: string; price: string };

let nextKey = 1;
const newLine = (product_id: number | "" = "", qty = "", price = ""): Line => ({ key: nextKey++, product_id, qty, price });

/**
 * Création d'une demande d'achat, ou reprise d'un brouillon (id fourni),
 * y compris ceux créés par le module Demandes pour un reliquat.
 */
export function PurchaseRequestForm({ id }: { id?: number }) {
  const t = useTranslations("Procurement");
  const format = useFormatter();
  const ctx = useSession();
  const router = useRouter();
  const [options, setOptions] = useState<PurchaseOptions | null>(null);
  const [products, setProducts] = useState<Product[]>([]);
  const [draft, setDraft] = useState<PurchaseRequestDetail | null>(null);
  const [orgId, setOrgId] = useState<number | "">("");
  const [departmentId, setDepartmentId] = useState<number | "">("");
  const [justification, setJustification] = useState("");
  const [budgetLine, setBudgetLine] = useState("");
  const [currency, setCurrency] = useState("USD");
  const [lines, setLines] = useState<Line[]>([newLine()]);
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    procurementApi
      .options(ctx)
      .then((o) => {
        setOptions(o);
        if (!id && o.organizations.length === 1) setOrgId(o.organizations[0].id);
      })
      .catch(() =>
        setOptions({ organizations: [], departments: [], warehouses: [], suppliers: [], currencies: ["USD"], quotation_threshold: 0, min_quotations: 3 }),
      );
    stockApi.products(ctx, { active: true, limit: 200 }).then((r) => setProducts(r.data)).catch(() => setProducts([]));
    if (id) {
      procurementApi
        .request(ctx, id)
        .then((d) => {
          setDraft(d);
          setOrgId(d.organization.id);
          setDepartmentId(d.department?.id ?? "");
          setJustification(d.justification ?? "");
          setBudgetLine(d.budget_line ?? "");
          setCurrency(d.currency);
          setLines(d.items.map((i) => newLine(i.product.id, String(i.quantity), i.estimated_unit_price === null ? "" : String(i.estimated_unit_price))));
        })
        .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }
  }, [ctx, id, t]);

  if (!ctx || options === null) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  const update = (key: number, patch: Partial<Line>) => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)));
  const filled = lines.filter((l) => l.product_id !== "" && parseNumber(l.qty) > 0);
  const ready = orgId !== "" && filled.length > 0;
  const total = filled.reduce((sum, l) => sum + parseNumber(l.qty) * (l.price.trim() === "" ? 0 : parseNumber(l.price)), 0);

  async function save(submit: boolean) {
    if (orgId === "") return;
    setPending(true);
    setError(null);
    const body: PurchaseRequestInput = {
      department_id: departmentId === "" ? null : departmentId,
      justification: justification.trim() || undefined,
      budget_line: budgetLine.trim() || undefined,
      currency,
      items: filled.map((l) => ({
        product_id: Number(l.product_id),
        quantity: parseNumber(l.qty),
        estimated_unit_price: l.price.trim() === "" ? null : parseNumber(l.price),
      })),
    };
    try {
      let saved: PurchaseRequestDetail;
      if (draft) {
        saved = await procurementApi.updateRequest(session, draft.id, body);
        if (submit) saved = await procurementApi.submit(session, saved.id);
      } else {
        saved = await procurementApi.createRequest(session, { ...body, organization_id: orgId, submit });
      }
      router.replace(`/procurement/${saved.id}`);
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
      setPending(false);
    }
  }

  const departments = options.departments.filter((d) => d.organization_id === orgId);

  return (
    <>
      <ProcurementNav user={session.user} current={draft ? null : "new"} />
      <h1>{draft ? t("form.editTitle", { number: draft.number }) : t("form.newTitle")}</h1>
      <p className="muted">{t("form.intro")}</p>
      {draft?.origin_request && <p className="muted">{t("form.fromRequest", { number: draft.origin_request.number })}</p>}

      {options.organizations.length === 0 && !draft ? (
        <p className="muted">{t("form.noOrganization")}</p>
      ) : (
        <form
          className="card form-grid"
          onSubmit={(e: FormEvent<HTMLFormElement>) => {
            e.preventDefault();
            void save(false);
          }}
        >
          <label>
            {t("form.organization")}
            <select required disabled={!!draft} value={orgId} onChange={(e) => {
              setOrgId(e.target.value === "" ? "" : Number(e.target.value));
              setDepartmentId("");
            }}>
              <option value="">—</option>
              {(draft ? [{ id: draft.organization.id, code: draft.organization.code, name: draft.organization.code }] : options.organizations).map((o) => (
                <option key={o.id} value={o.id}>
                  {o.code}
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("form.department")}
            <select value={departmentId} onChange={(e) => setDepartmentId(e.target.value === "" ? "" : Number(e.target.value))}>
              <option value="">{t("form.noDepartment")}</option>
              {departments.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.name}
                </option>
              ))}
            </select>
          </label>
          <label>
            {t("form.budgetLine")}
            <input value={budgetLine} onChange={(e) => setBudgetLine(e.target.value)} />
          </label>
          <label>
            {t("form.currency")}
            <select value={currency} onChange={(e) => setCurrency(e.target.value)}>
              {options.currencies.map((c) => (
                <option key={c} value={c}>
                  {c}
                </option>
              ))}
            </select>
          </label>
          <label className="wide">
            {t("form.justification")}
            <input value={justification} onChange={(e) => setJustification(e.target.value)} placeholder={t("form.justificationPlaceholder")} />
          </label>

          {lines.map((line, index) => (
            <fieldset key={line.key} className="line wide">
              <legend>{t("form.lineN", { n: index + 1 })}</legend>
              <label className="grow">
                {t("form.product")}
                <select required value={line.product_id} onChange={(e) => {
                  const pid = e.target.value === "" ? "" : Number(e.target.value);
                  const ref = products.find((p) => p.id === pid)?.reference_price;
                  update(line.key, { product_id: pid, price: line.price || (ref == null ? "" : String(ref)) });
                }}>
                  <option value="">{t("form.chooseProduct")}</option>
                  {products.map((p) => (
                    <option key={p.id} value={p.id}>
                      {p.name} ({p.code})
                    </option>
                  ))}
                </select>
              </label>
              <label>
                {t("form.quantity")}
                <input required inputMode="decimal" value={line.qty} onChange={(e) => update(line.key, { qty: e.target.value })} />
              </label>
              <label>
                {t("form.unitPrice")}
                <input inputMode="decimal" value={line.price} onChange={(e) => update(line.key, { price: e.target.value })} />
              </label>
              {lines.length > 1 && (
                <button type="button" className="secondary small" onClick={() => setLines((ls) => ls.filter((l) => l.key !== line.key))}>
                  {t("form.removeLine")}
                </button>
              )}
            </fieldset>
          ))}

          <div className="actions wide">
            <button type="button" className="secondary" onClick={() => setLines((ls) => [...ls, newLine()])}>
              {t("form.addLine")}
            </button>
            <span className="muted">{t("form.estimatedTotal", { total: format.number(total, { style: "currency", currency }) })}</span>
          </div>
          {options.quotation_threshold > 0 && total >= options.quotation_threshold && (
            <p className="muted wide">{t("form.competitionNotice", { min: options.min_quotations })}</p>
          )}

          {error && <p role="alert" className="form-error wide">{error}</p>}
          <div className="actions wide">
            <button type="submit" className="secondary" disabled={pending || !ready}>
              {pending ? t("form.saving") : t("form.saveDraft")}
            </button>
            <button type="button" disabled={pending || !ready} onClick={() => void save(true)}>
              {t("form.saveAndSubmit")}
            </button>
          </div>
        </form>
      )}
    </>
  );
}
