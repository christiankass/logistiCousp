"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useMemo, useState, type FormEvent } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { stockApi, type FefoLot, type Movement, type Product, type Warehouse } from "@/lib/stock";
import { useSession, type SessionContext } from "../useSession";
import { StockNav } from "./StockNav";
import { WarehouseSelect } from "./WarehouseSelect";

type Kind = "receipt" | "issue";

type Line = {
  key: number;
  product_id: number | "";
  quantity: string;
  lot_number: string;
  expiry_date: string;
  unit_cost: string;
  lot_id: number | "";
  fefo_deviation_reason: string;
};

let nextKey = 1;
const newLine = (): Line => ({
  key: nextKey++, product_id: "", quantity: "", lot_number: "", expiry_date: "", unit_cost: "", lot_id: "", fefo_deviation_reason: "",
});

const num = (v: string) => Number(v.replace(",", ".").replace(/\s/g, ""));

/**
 * Saisie d'une entrée (réception, stock initial) ou d'une sortie directe
 * motivée. Pour une sortie, les lots proposés suivent FEFO ; choisir un autre
 * lot demande un motif (RG-13).
 */
export function MovementForm({ kind }: { kind: Kind }) {
  const t = useTranslations("Stock");
  const ctx = useSession();
  const [warehouses, setWarehouses] = useState<Warehouse[]>([]);
  const [products, setProducts] = useState<Product[]>([]);
  const [warehouseId, setWarehouseId] = useState<number | "">("");
  const [type, setType] = useState("RECEPTION");
  const [reason, setReason] = useState("");
  const [lines, setLines] = useState<Line[]>([newLine()]);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<Movement[] | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    stockApi
      .warehouses(ctx)
      .then((all) => {
        const allowed = all.filter((w) => (kind === "receipt" ? w.can.receive : w.can.issue) && w.is_active);
        setWarehouses(allowed);
        if (allowed.length === 1) setWarehouseId(allowed[0].id);
      })
      .catch(() => setWarehouses([]));
    stockApi.products(ctx, { active: true, limit: 200 }).then((r) => setProducts(r.data)).catch(() => setProducts([]));
  }, [ctx, kind]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;

  const update = (key: number, patch: Partial<Line>) => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)));

  async function onSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (warehouseId === "") return;
    setPending(true);
    setError(null);
    try {
      const filled = lines.filter((l) => l.product_id !== "" && l.quantity !== "");
      const movements =
        kind === "receipt"
          ? await stockApi.receive(session, {
              warehouse_id: warehouseId,
              movement_type: type,
              reason: reason.trim() || undefined,
              lines: filled.map((l) => ({
                product_id: Number(l.product_id),
                quantity: num(l.quantity),
                lot_number: l.lot_number.trim() || undefined,
                expiry_date: l.expiry_date || undefined,
                unit_cost: l.unit_cost === "" ? undefined : num(l.unit_cost),
              })),
            })
          : await stockApi.issue(session, {
              warehouse_id: warehouseId,
              reason: reason.trim(),
              lines: filled.map((l) => ({
                product_id: Number(l.product_id),
                quantity: num(l.quantity),
                lot_id: l.lot_id === "" ? undefined : l.lot_id,
                fefo_deviation_reason: l.fefo_deviation_reason.trim() || undefined,
              })),
            });
      setDone(movements);
      setLines([newLine()]);
      setReason("");
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    } finally {
      setPending(false);
    }
  }

  const ready =
    warehouseId !== "" &&
    lines.some((l) => l.product_id !== "" && num(l.quantity) > 0) &&
    (kind === "receipt" || reason.trim().length >= 3);

  return (
    <>
      <StockNav user={session.user} />
      <h1>{t(`${kind}.title`)}</h1>
      <p className="muted">{t(`${kind}.intro`)}</p>

      {done && (
        <div className="card form-ok" role="status">
          <p>{t("savedMovements", { count: done.length })}</p>
          <Link href="/stock/movements">{t("seeMovements")}</Link>
        </div>
      )}

      {warehouses.length === 0 ? (
        <p className="muted">{t(`${kind}.noWarehouse`)}</p>
      ) : (
        <form className="card form-grid" onSubmit={onSubmit}>
          <label>
            {t("warehouse")}
            <WarehouseSelect id="wh" warehouses={warehouses} value={warehouseId} onChange={setWarehouseId} />
          </label>
          {kind === "receipt" && (
            <label>
              {t("receipt.type")}
              <select value={type} onChange={(e) => setType(e.target.value)}>
                <option value="RECEPTION">{t("types.RECEPTION")}</option>
                <option value="STOCK_INITIAL">{t("types.STOCK_INITIAL")}</option>
              </select>
            </label>
          )}
          <label className="wide">
            {kind === "receipt" ? t("receipt.origin") : t("issue.reason")}
            <input
              required={kind === "issue"}
              minLength={kind === "issue" ? 3 : undefined}
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              placeholder={t(`${kind}.reasonPlaceholder`)}
            />
          </label>

          {lines.map((line, index) => (
            <LineEditor
              key={line.key}
              kind={kind}
              index={index}
              line={line}
              products={products}
              warehouseId={warehouseId}
              ctx={session}
              onChange={(patch) => update(line.key, patch)}
              onRemove={lines.length > 1 ? () => setLines((ls) => ls.filter((l) => l.key !== line.key)) : undefined}
            />
          ))}

          <div className="actions wide">
            <button type="button" className="secondary" onClick={() => setLines((ls) => [...ls, newLine()])}>
              {t("addLine")}
            </button>
          </div>

          {error && <p role="alert" className="form-error wide">{error}</p>}
          <div className="actions wide">
            <button type="submit" disabled={pending || !ready}>
              {pending ? t("saving") : t(`${kind}.submit`)}
            </button>
          </div>
        </form>
      )}
    </>
  );
}

type LineProps = {
  kind: Kind;
  index: number;
  line: Line;
  products: Product[];
  warehouseId: number | "";
  ctx: SessionContext;
  onChange: (patch: Partial<Line>) => void;
  onRemove?: () => void;
};

function LineEditor({ kind, index, line, products, warehouseId, ctx, onChange, onRemove }: LineProps) {
  const t = useTranslations("Stock");
  const format = useFormatter();
  const product = useMemo(() => products.find((p) => p.id === line.product_id), [products, line.product_id]);
  const [lots, setLots] = useState<FefoLot[] | null>(null);

  useEffect(() => {
    if (kind !== "issue" || line.product_id === "" || warehouseId === "") {
      setLots(null);
      return;
    }
    stockApi.fefo(ctx, Number(line.product_id), warehouseId).then(setLots).catch(() => setLots([]));
  }, [kind, line.product_id, warehouseId, ctx]);

  const available = (lots ?? []).reduce((s, l) => s + l.qty_available, 0);
  const deviates = kind === "issue" && line.lot_id !== "" && lots !== null && lots.length > 0 && lots[0].lot_id !== line.lot_id;
  const date = (d: string | null) => (d ? format.dateTime(new Date(`${d}T00:00:00`), "short") : t("noExpiry"));

  return (
    <fieldset className="line wide">
      <legend>{t("lineN", { n: index + 1 })}</legend>
      <label className="grow">
        {t("product")}
        <select required value={line.product_id} onChange={(e) => onChange({ product_id: e.target.value === "" ? "" : Number(e.target.value), lot_id: "" })}>
          <option value="">{t("chooseProduct")}</option>
          {products.map((p) => (
            <option key={p.id} value={p.id}>
              {p.name} ({p.code})
            </option>
          ))}
        </select>
      </label>
      <label>
        {t("quantity")} {product && <span className="muted small">({product.unit.name})</span>}
        <input required inputMode="decimal" value={line.quantity} onChange={(e) => onChange({ quantity: e.target.value })} />
      </label>

      {kind === "receipt" && product?.is_lot_tracked && (
        <>
          <label>
            {t("lot")}
            <input required value={line.lot_number} onChange={(e) => onChange({ lot_number: e.target.value })} />
          </label>
          <label>
            {t("expiry")}
            <input type="date" required={product.is_perishable} value={line.expiry_date} onChange={(e) => onChange({ expiry_date: e.target.value })} />
          </label>
        </>
      )}
      {kind === "receipt" && (
        <label>
          {t("receipt.unitCost")}
          <input inputMode="decimal" value={line.unit_cost} onChange={(e) => onChange({ unit_cost: e.target.value })} />
        </label>
      )}

      {kind === "issue" && lots !== null && (
        <>
          <p className="muted small grow">
            {lots.length === 0 ? t("issue.noLot") : t("issue.available", { qty: format.number(available, "quantity") })}
          </p>
          {lots.length > 1 && (
            <label className="grow">
              {t("lot")}
              <select value={line.lot_id} onChange={(e) => onChange({ lot_id: e.target.value === "" ? "" : Number(e.target.value) })}>
                <option value="">{t("issue.fefoAuto")}</option>
                {lots.map((l) => (
                  <option key={l.lot_id} value={l.lot_id}>
                    {l.lot_number === "SANS-LOT" ? t("noLot") : l.lot_number} · {date(l.expiry_date)} · {format.number(l.qty_available, "quantity")}
                  </option>
                ))}
              </select>
            </label>
          )}
          {deviates && (
            <label className="grow">
              {t("issue.deviationReason", { lot: lots[0].lot_number })}
              <input required value={line.fefo_deviation_reason} onChange={(e) => onChange({ fefo_deviation_reason: e.target.value })} />
            </label>
          )}
        </>
      )}

      {onRemove && (
        <button type="button" className="secondary small" onClick={onRemove}>
          {t("removeLine")}
        </button>
      )}
    </fieldset>
  );
}
