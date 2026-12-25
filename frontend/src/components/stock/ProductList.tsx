"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { ApiError } from "@/lib/auth";
import { stockApi, type Category, type Product, type Unit } from "@/lib/stock";
import {
  Alert,
  Badge,
  Button,
  ButtonGroup,
  Checkbox,
  CheckField,
  Field,
  Fieldset,
  FilterBar,
  FormGrid,
  Input,
  PageTitle,
  SectionTitle,
  Select,
  Table,
  Td,
  Th,
  Tr,
} from "../ui";
import { hasCapability, useSession } from "../useSession";
import { StockNav } from "./StockNav";

type Draft = {
  id?: number;
  code: string;
  name_fr: string;
  name_en: string;
  category_id: number | "";
  unit_code: string;
  is_perishable: boolean;
  is_lot_tracked: boolean;
  requires_cold_chain: boolean;
  requires_qc: boolean;
  min_shelf_life_days: number;
  reference_price: string;
  is_active: boolean;
};

const emptyDraft: Draft = {
  code: "", name_fr: "", name_en: "", category_id: "", unit_code: "", is_perishable: false, is_lot_tracked: false,
  requires_cold_chain: false, requires_qc: false, min_shelf_life_days: 0, reference_price: "", is_active: true,
};

/** Liste des produits avec recherche approximative, création et modification. */
export function ProductList() {
  const t = useTranslations("Stock");
  const format = useFormatter();
  const ctx = useSession();
  const [q, setQ] = useState("");
  const [products, setProducts] = useState<Product[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [categories, setCategories] = useState<Category[]>([]);
  const [units, setUnits] = useState<Unit[]>([]);
  const [draft, setDraft] = useState<Draft | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState<string | null>(null);
  const [pending, setPending] = useState(false);
  const [reload, setReload] = useState(0);

  const canManage = ctx ? hasCapability(ctx.user, "catalog.manage") : false;

  useEffect(() => {
    if (!ctx) return;
    const timer = setTimeout(() => {
      stockApi
        .products(ctx, { q, limit: 50, translations: "all" })
        .then((r) => {
          setProducts(r.data);
          setCursor(r.next_cursor);
        })
        .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }, 250);
    return () => clearTimeout(timer);
  }, [ctx, q, reload, t]);

  useEffect(() => {
    if (!ctx || !canManage) return;
    stockApi.categories(ctx).then(setCategories).catch(() => undefined);
    stockApi.units(ctx).then(setUnits).catch(() => undefined);
  }, [ctx, canManage]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;

  async function loadMore() {
    if (!ctx || !cursor) return;
    const r = await stockApi.products(ctx, { q, limit: 50, cursor, translations: "all" });
    setProducts((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  function edit(p: Product) {
    setSaved(null);
    setError(null);
    setDraft({
      id: p.id, code: p.code, name_fr: p.name_translations?.fr ?? p.name, name_en: p.name_translations?.en ?? p.name,
      category_id: p.category.id, unit_code: p.unit.code, is_perishable: p.is_perishable, is_lot_tracked: p.is_lot_tracked,
      requires_cold_chain: p.requires_cold_chain, requires_qc: p.requires_qc, min_shelf_life_days: p.min_shelf_life_days,
      reference_price: p.reference_price === null ? "" : String(p.reference_price), is_active: p.is_active,
    });
  }

  async function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!ctx || !draft) return;
    setPending(true);
    setError(null);
    const body = {
      ...draft,
      id: undefined,
      reference_price: draft.reference_price === "" ? null : Number(draft.reference_price.replace(",", ".")),
      // RG-12 : périssable implique suivi par lot.
      is_lot_tracked: draft.is_lot_tracked || draft.is_perishable,
    };
    try {
      const p = draft.id ? await stockApi.updateProduct(ctx, draft.id, body) : await stockApi.createProduct(ctx, body);
      setSaved(t("products.saved", { code: p.code }));
      setDraft(null);
      setReload((n) => n + 1);
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    } finally {
      setPending(false);
    }
  }

  const set = <K extends keyof Draft>(key: K, value: Draft[K]) => setDraft((d) => (d ? { ...d, [key]: value } : d));

  return (
    <>
      <StockNav user={ctx.user} />
      <PageTitle>{t("products.title")}</PageTitle>

      <FilterBar>
        <Field>
          {t("search")}
          <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("searchPlaceholder")} />
        </Field>
        {canManage && !draft && (
          <Button type="button" onClick={() => { setSaved(null); setDraft({ ...emptyDraft }); }}>
            {t("products.new")}
          </Button>
        )}
      </FilterBar>

      {saved && <Alert tone="success" role="status">{saved}</Alert>}
      {error && !draft && <Alert role="alert" tone="danger">{error}</Alert>}

      {draft && (
        <FormGrid card onSubmit={onSubmit}>
          <SectionTitle>{draft.id ? t("products.editTitle", { code: draft.code }) : t("products.new")}</SectionTitle>
          <Field>
            {t("products.code")}
            <Input required value={draft.code} onChange={(e) => set("code", e.target.value)} />
          </Field>
          <Field>
            {t("products.nameFr")}
            <Input required lang="fr" value={draft.name_fr} onChange={(e) => set("name_fr", e.target.value)} />
          </Field>
          <Field>
            {t("products.nameEn")}
            <Input required lang="en" value={draft.name_en} onChange={(e) => set("name_en", e.target.value)} />
          </Field>
          <Field>
            {t("products.category")}
            <Select required value={draft.category_id} onChange={(e) => set("category_id", e.target.value === "" ? "" : Number(e.target.value))}>
              <option value="">—</option>
              {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </Select>
          </Field>
          <Field>
            {t("products.unit")}
            <Select required value={draft.unit_code} onChange={(e) => set("unit_code", e.target.value)}>
              <option value="">—</option>
              {units.map((u) => <option key={u.code} value={u.code}>{u.name} ({u.code})</option>)}
            </Select>
          </Field>
          <Field>
            {t("products.price")}
            <Input inputMode="decimal" value={draft.reference_price} onChange={(e) => set("reference_price", e.target.value)} />
          </Field>
          <Field>
            {t("products.minShelfLife")}
            <Input type="number" min={0} value={draft.min_shelf_life_days} onChange={(e) => set("min_shelf_life_days", Number(e.target.value))} />
          </Field>
          <Fieldset layout="checks">
            {(["is_perishable", "is_lot_tracked", "requires_cold_chain", "requires_qc", "is_active"] as const).map((key) => (
              <CheckField key={key}>
                <Checkbox
                  checked={key === "is_lot_tracked" ? draft.is_lot_tracked || draft.is_perishable : draft[key]}
                  disabled={key === "is_lot_tracked" && draft.is_perishable}
                  onChange={(e) => set(key, e.target.checked)}
                />
                {t(`products.flags.${key}`)}
              </CheckField>
            ))}
          </Fieldset>
          {error && <Alert role="alert" tone="danger">{error}</Alert>}
          <ButtonGroup>
            <Button type="submit" disabled={pending}>{pending ? t("saving") : t("save")}</Button>
            <Button type="button" variant="secondary" onClick={() => { setDraft(null); setError(null); }}>{t("cancel")}</Button>
          </ButtonGroup>
        </FormGrid>
      )}

      {products === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : products.length === 0 ? (
        <p className="text-muted">{t("products.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("product")}</Th>
              <Th>{t("products.category")}</Th>
              <Th>{t("products.unit")}</Th>
              <Th align="right">{t("overview.available")}</Th>
              <Th align="right">{t("products.price")}</Th>
              {canManage && <Th />}
            </Tr>
          </thead>
          <tbody>
            {products.map((p) => (
              <Tr key={p.id} dimmed={!p.is_active}>
                <Td>
                  <strong>{p.name}</strong>
                  <div className="text-xs text-muted">
                    {p.code}
                    {p.is_perishable && <Badge>{t("products.flags.is_perishable")}</Badge>}
                    {p.requires_cold_chain && <Badge>{t("products.flags.requires_cold_chain")}</Badge>}
                    {!p.is_active && <Badge tone="warn">{t("products.inactive")}</Badge>}
                  </div>
                </Td>
                <Td>{p.category.name}</Td>
                <Td>{p.unit.name}</Td>
                <Td align="right">{format.number(p.stock.available, "quantity")}</Td>
                <Td align="right">{p.reference_price === null ? "—" : format.number(p.reference_price, "usd")}</Td>
                {canManage && (
                  <Td>
                    <Button type="button" variant="secondary" size="sm" onClick={() => edit(p)}>{t("edit")}</Button>
                  </Td>
                )}
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
      {cursor && (
        <Button type="button" variant="secondary" onClick={loadMore}>{t("loadMore")}</Button>
      )}
    </>
  );
}
