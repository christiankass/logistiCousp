"use client";

import { useTranslations } from "next-intl";
import { useEffect, useMemo, useState, type FormEvent } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { PRIORITIES, requestsApi, type DraftInput, type Priority, type RequestDetail, type RequestOptions } from "@/lib/requests";
import { stockApi, type Product } from "@/lib/stock";
import { Alert, Button, ButtonGroup, Checkbox, CheckField, Field, Fieldset, FormGrid, Input, Legend, PageTitle, Select } from "../ui";
import { useSession } from "../useSession";
import { RequestNav } from "./RequestNav";

type Line = { key: number; product_id: number | ""; qty: string; comment: string };

let nextKey = 1;
const newLine = (product_id: number | "" = "", qty = "", comment = ""): Line => ({ key: nextKey++, product_id, qty, comment });
const num = (v: string) => Number(v.replace(",", ".").replace(/\s/g, ""));

/**
 * Création d'une demande, ou modification d'un brouillon (id fourni).
 * « Enregistrer et soumettre » envoie la demande dans le circuit de validation.
 */
export function RequestForm({ id }: { id?: number }) {
  const t = useTranslations("Requests");
  const ctx = useSession();
  const router = useRouter();
  const [options, setOptions] = useState<RequestOptions | null>(null);
  const [products, setProducts] = useState<Product[]>([]);
  const [draft, setDraft] = useState<RequestDetail | null>(null);
  const [departmentId, setDepartmentId] = useState<number | "">("");
  const [siteId, setSiteId] = useState<number | "">("");
  const [warehouseId, setWarehouseId] = useState<number | "">("");
  const [priority, setPriority] = useState<Priority>("NORMALE");
  const [neededBy, setNeededBy] = useState("");
  const [justification, setJustification] = useState("");
  const [allowPartial, setAllowPartial] = useState(false);
  const [lines, setLines] = useState<Line[]>([newLine()]);
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    requestsApi
      .options(ctx)
      .then((o) => {
        setOptions(o);
        if (!id && o.departments.length === 1) {
          setDepartmentId(o.departments[0].id);
          setSiteId(o.departments[0].site_id ?? "");
        }
      })
      .catch(() => setOptions({ departments: [], sites: [], warehouses: [], priorities: [...PRIORITIES] }));
    stockApi.products(ctx, { active: true, limit: 200 }).then((r) => setProducts(r.data)).catch(() => setProducts([]));
    if (id) {
      requestsApi.show(ctx, id).then((d) => {
        setDraft(d);
        setDepartmentId(d.department.id);
        setSiteId(d.destination_site.id);
        setWarehouseId(d.preferred_warehouse?.id ?? "");
        setPriority(d.priority);
        setNeededBy(d.needed_by ?? "");
        setJustification(d.justification ?? "");
        setAllowPartial(d.allow_partial);
        setLines(d.items.map((i) => newLine(i.product.id, String(i.qty_requested), i.comment ?? "")));
      }).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }
  }, [ctx, id, t]);

  const orgId = useMemo(
    () => options?.departments.find((d) => d.id === departmentId)?.organization.id,
    [options, departmentId],
  );

  if (!ctx || options === null) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;

  const update = (key: number, patch: Partial<Line>) => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)));
  const filled = lines.filter((l) => l.product_id !== "" && num(l.qty) > 0);
  const ready = departmentId !== "" && filled.length > 0;

  async function save(submit: boolean) {
    if (departmentId === "") return;
    setPending(true);
    setError(null);
    const body: DraftInput = {
      department_id: departmentId,
      destination_site_id: siteId === "" ? undefined : siteId,
      preferred_warehouse_id: warehouseId === "" ? null : warehouseId,
      priority,
      needed_by: neededBy || null,
      justification: justification.trim() || undefined,
      allow_partial: allowPartial,
      items: filled.map((l) => ({ product_id: Number(l.product_id), qty_requested: num(l.qty), comment: l.comment.trim() || undefined })),
    };
    try {
      let saved: RequestDetail;
      if (draft) {
        saved = await requestsApi.update(session, draft.id, draft.version, body);
        if (submit) saved = await requestsApi.submit(session, saved.id, saved.version);
      } else {
        saved = await requestsApi.create(session, { ...body, submit });
      }
      router.replace(`/requests/${saved.id}`);
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
      setPending(false);
    }
  }

  const sites = options.sites.filter((s) => s.organization_id === orgId);
  const warehouses = options.warehouses.filter((w) => w.organization_id === orgId);

  return (
    <>
      <RequestNav user={session.user} current={draft ? null : "new"} />
      <PageTitle>{draft ? t("form.editTitle", { number: draft.number }) : t("form.newTitle")}</PageTitle>
      <p className="text-muted">{t("form.intro")}</p>

      {options.departments.length === 0 ? (
        <p className="text-muted">{t("form.noDepartment")}</p>
      ) : (
        <FormGrid card onSubmit={(e: FormEvent<HTMLFormElement>) => {
            e.preventDefault();
            void save(false);
          }}>
          <Field>
            {t("form.department")}
            <Select
              required
              value={departmentId}
              onChange={(e) => {
                const value = e.target.value === "" ? "" : Number(e.target.value);
                setDepartmentId(value);
                setSiteId(options.departments.find((d) => d.id === value)?.site_id ?? "");
                setWarehouseId("");
              }}
            >
              <option value="">—</option>
              {options.departments.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.name} ({d.organization.code})
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("form.site")}
            <Select required value={siteId} onChange={(e) => setSiteId(e.target.value === "" ? "" : Number(e.target.value))}>
              <option value="">—</option>
              {sites.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("form.warehouse")}
            <Select value={warehouseId} onChange={(e) => setWarehouseId(e.target.value === "" ? "" : Number(e.target.value))}>
              <option value="">{t("form.noPreference")}</option>
              {warehouses.map((w) => (
                <option key={w.id} value={w.id}>
                  {w.code} – {w.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("form.priority")}
            <Select value={priority} onChange={(e) => setPriority(e.target.value as Priority)}>
              {PRIORITIES.map((p) => (
                <option key={p} value={p}>
                  {t(`priority.${p}`)}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("form.neededBy")}
            <Input type="date" value={neededBy} onChange={(e) => setNeededBy(e.target.value)} />
          </Field>
          <Field className="col-span-full">
            {t("form.justification")}
            <Input value={justification} onChange={(e) => setJustification(e.target.value)} placeholder={t("form.justificationPlaceholder")} />
          </Field>
          <CheckField className="col-span-full">
            <Checkbox checked={allowPartial} onChange={(e) => setAllowPartial(e.target.checked)} />
            {t("form.allowPartial")}
          </CheckField>

          {lines.map((line, index) => (
            <Fieldset key={line.key} layout="line">
              <Legend>{t("form.lineN", { n: index + 1 })}</Legend>
              <Field className="grow basis-64">
                {t("form.product")}
                <Select required value={line.product_id} onChange={(e) => update(line.key, { product_id: e.target.value === "" ? "" : Number(e.target.value) })}>
                  <option value="">{t("form.chooseProduct")}</option>
                  {products.map((p) => (
                    <option key={p.id} value={p.id}>
                      {p.name} ({p.code})
                    </option>
                  ))}
                </Select>
              </Field>
              <Field className="basis-40">
                {t("form.quantity")}{" "}
                <span className="text-sm text-muted">{products.find((p) => p.id === line.product_id)?.unit.name}</span>
                <Input required inputMode="decimal" value={line.qty} onChange={(e) => update(line.key, { qty: e.target.value })} />
              </Field>
              <Field className="grow basis-64">
                {t("form.comment")}
                <Input value={line.comment} onChange={(e) => update(line.key, { comment: e.target.value })} />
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
          </ButtonGroup>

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
