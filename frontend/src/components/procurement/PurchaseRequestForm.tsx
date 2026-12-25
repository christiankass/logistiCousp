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
import { Alert, Button, ButtonGroup, Field, Fieldset, FormGrid, Input, Legend, PageTitle, Select } from "../ui";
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

  if (!ctx || options === null) return <p className="text-muted">{t("loading")}</p>;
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
      <PageTitle>{draft ? t("form.editTitle", { number: draft.number }) : t("form.newTitle")}</PageTitle>
      <p className="text-muted">{t("form.intro")}</p>
      {draft?.origin_request && <p className="text-muted">{t("form.fromRequest", { number: draft.origin_request.number })}</p>}

      {options.organizations.length === 0 && !draft ? (
        <p className="text-muted">{t("form.noOrganization")}</p>
      ) : (
        <FormGrid
          card
          onSubmit={(e: FormEvent<HTMLFormElement>) => {
            e.preventDefault();
            void save(false);
          }}
        >
          <Field>
            {t("form.organization")}
            <Select required disabled={!!draft} value={orgId} onChange={(e) => {
              setOrgId(e.target.value === "" ? "" : Number(e.target.value));
              setDepartmentId("");
            }}>
              <option value="">—</option>
              {(draft ? [{ id: draft.organization.id, code: draft.organization.code, name: draft.organization.code }] : options.organizations).map((o) => (
                <option key={o.id} value={o.id}>
                  {o.code}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("form.department")}
            <Select value={departmentId} onChange={(e) => setDepartmentId(e.target.value === "" ? "" : Number(e.target.value))}>
              <option value="">{t("form.noDepartment")}</option>
              {departments.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("form.budgetLine")}
            <Input value={budgetLine} onChange={(e) => setBudgetLine(e.target.value)} />
          </Field>
          <Field>
            {t("form.currency")}
            <Select value={currency} onChange={(e) => setCurrency(e.target.value)}>
              {options.currencies.map((c) => (
                <option key={c} value={c}>
                  {c}
                </option>
              ))}
            </Select>
          </Field>
          <Field className="col-span-full">
            {t("form.justification")}
            <Input value={justification} onChange={(e) => setJustification(e.target.value)} placeholder={t("form.justificationPlaceholder")} />
          </Field>

          {lines.map((line, index) => (
            <Fieldset key={line.key} layout="line">
              <Legend>{t("form.lineN", { n: index + 1 })}</Legend>
              <Field className="grow basis-64">
                {t("form.product")}
                <Select required value={line.product_id} onChange={(e) => {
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
                </Select>
              </Field>
              <Field className="basis-40">
                {t("form.quantity")}
                <Input required inputMode="decimal" value={line.qty} onChange={(e) => update(line.key, { qty: e.target.value })} />
              </Field>
              <Field className="basis-40">
                {t("form.unitPrice")}
                <Input inputMode="decimal" value={line.price} onChange={(e) => update(line.key, { price: e.target.value })} />
              </Field>
              {lines.length > 1 && (
                <Button type="button" variant="secondary" size="sm" onClick={() => setLines((ls) => ls.filter((l) => l.key !== line.key))}>
                  {t("form.removeLine")}
                </Button>
              )}
            </Fieldset>
          ))}

          <ButtonGroup className="col-span-full">
            <Button type="button" variant="secondary" onClick={() => setLines((ls) => [...ls, newLine()])}>
              {t("form.addLine")}
            </Button>
            <span className="text-muted">{t("form.estimatedTotal", { total: format.number(total, { style: "currency", currency }) })}</span>
          </ButtonGroup>
          {options.quotation_threshold > 0 && total >= options.quotation_threshold && (
            <p className="col-span-full text-muted">{t("form.competitionNotice", { min: options.min_quotations })}</p>
          )}

          {error && <Alert role="alert" tone="danger" className="col-span-full">{error}</Alert>}
          <ButtonGroup className="col-span-full">
            <Button type="submit" variant="secondary" disabled={pending || !ready}>
              {pending ? t("form.saving") : t("form.saveDraft")}
            </Button>
            <Button type="button" disabled={pending || !ready} onClick={() => void save(true)}>
              {t("form.saveAndSubmit")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
    </>
  );
}
