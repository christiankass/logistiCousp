"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { parseNumber } from "@/lib/procurement";
import { stockApi, type Balance } from "@/lib/stock";
import { transferApi } from "@/lib/stockops";
import { Alerts, Button, ButtonGroup, Field, Fieldset, FormGrid, Input, Legend, PageTitle, Select, TextLink } from "../ui";
import { useSession } from "../useSession";
import { StockNav } from "./StockNav";

type Options = Awaited<ReturnType<typeof transferApi.options>>;
type Line = { key: number; product: string; quantity: string };

/** Nouveau transfert (US-601) : lots choisis en FEFO par le serveur. */
export function TransferForm() {
  const t = useTranslations("StockOps");
  const format = useFormatter();
  const ctx = useSession();
  const router = useRouter();
  const [options, setOptions] = useState<Options | null>(null);
  const [source, setSource] = useState("");
  const [dest, setDest] = useState("");
  const [stock, setStock] = useState<Balance[]>([]);
  const [lines, setLines] = useState<Line[]>([{ key: 0, product: "", quantity: "" }]);
  const [notes, setNotes] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    transferApi.options(ctx).then((o) => {
      setOptions(o);
      setSource(String(o.sources[0]?.id ?? ""));
    }).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, t]);

  useEffect(() => {
    if (!ctx || !source) return;
    stockApi.balances(ctx, { warehouse_id: Number(source), only_in_stock: true }).then(setStock).catch(() => setStock([]));
  }, [ctx, source]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;
  const available = (product: string) => stock.find((b) => b.product.id === Number(product))?.qty_available ?? 0;

  const submit = (send: boolean) => async (e?: FormEvent) => {
    e?.preventDefault();
    setPending(true);
    setError(null);
    try {
      const created = await transferApi.create(session, {
        source_warehouse_id: Number(source), dest_warehouse_id: Number(dest), notes: notes || undefined, submit: send,
        lines: lines.filter((l) => l.product && l.quantity).map((l) => ({ product_id: Number(l.product), quantity: parseNumber(l.quantity) })),
      });
      router.push(`/stock/transfers/${created.id}`);
    } catch (err) {
      setError(err instanceof ApiError ? err.userMessage : t("networkError"));
      setPending(false);
    }
  };

  return (
    <>
      <StockNav user={session.user} />
      <p>
        <TextLink href="/stock/transfers">← {t("transfers.back")}</TextLink>
      </p>
      <PageTitle>{t("transfers.new")}</PageTitle>
      <p className="text-muted">{t("transfers.newIntro")}</p>
      <Alerts error={error} />
      {options && (
        <FormGrid card onSubmit={submit(true)}>
          <Field>
            {t("transfers.from")}
            <Select value={source} onChange={(e) => { setSource(e.target.value); setLines([{ key: Date.now(), product: "", quantity: "" }]); }}>
              {options.sources.map((w) => (
                <option key={w.id} value={w.id}>
                  {w.organization_code} · {w.code} – {w.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("transfers.to")}
            <Select required value={dest} onChange={(e) => setDest(e.target.value)}>
              <option value="">{t("choose")}</option>
              {options.destinations.filter((w) => String(w.id) !== source).map((w) => (
                <option key={w.id} value={w.id}>
                  {w.organization_code} · {w.code} – {w.name}
                </option>
              ))}
            </Select>
          </Field>
          <Fieldset>
            <Legend>{t("transfers.items")}</Legend>
            {lines.map((l, i) => (
              <div key={l.key} className="flex flex-wrap items-end gap-3 text-sm">
                <Field className="grow basis-48">
                  {t("product")}
                  <Select value={l.product} aria-label={t("transfers.productOf", { n: i + 1 })}
                    onChange={(e) => setLines((list) => list.map((x) => (x.key === l.key ? { ...x, product: e.target.value } : x)))}>
                    <option value="">{t("choose")}</option>
                    {stock.map((b) => (
                      <option key={b.product.id} value={b.product.id}>
                        {b.product.code} · {b.product.name}
                      </option>
                    ))}
                  </Select>
                </Field>
                <Field className="grow basis-48">
                  {t("quantity")}
                  <Input inputMode="decimal" aria-label={t("transfers.quantityOf", { n: i + 1 })} value={l.quantity}
                    onChange={(e) => setLines((list) => list.map((x) => (x.key === l.key ? { ...x, quantity: e.target.value } : x)))} />
                </Field>
                {l.product && <span className="text-sm text-muted">{t("transfers.available", { qty: format.number(available(l.product), "quantity") })}</span>}
              </div>
            ))}
            <Button type="button" variant="secondary" onClick={() => setLines((list) => [...list, { key: Date.now(), product: "", quantity: "" }])}>
              {t("transfers.addLine")}
            </Button>
          </Fieldset>
          <Field className="col-span-full">
            {t("notes")}
            <Input value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={1000} />
          </Field>
          <p className="col-span-full text-sm text-muted">{t("transfers.fefoHint")}</p>
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending || !dest}>{t("transfers.submitForValidation")}</Button>
            <Button type="button" variant="secondary" disabled={pending || !dest} onClick={() => void submit(false)()}>
              {t("transfers.saveDraft")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
    </>
  );
}
