"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { stockApi, type Balance, type Warehouse } from "@/lib/stock";
import { useSession } from "../useSession";
import { StockNav } from "./StockNav";
import { WarehouseSelect } from "./WarehouseSelect";

/** Quantités par entrepôt : par produit, ou détaillées par lot. */
export function StockOverview() {
  const t = useTranslations("Stock");
  const format = useFormatter();
  const ctx = useSession();
  const [warehouses, setWarehouses] = useState<Warehouse[]>([]);
  const [warehouseId, setWarehouseId] = useState<number | "">("");
  const [q, setQ] = useState("");
  const [byLot, setByLot] = useState(false);
  const [rows, setRows] = useState<Balance[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    stockApi.warehouses(ctx).then(setWarehouses).catch(() => setWarehouses([]));
  }, [ctx]);

  useEffect(() => {
    if (!ctx) return;
    const timer = setTimeout(() => {
      setError(null);
      stockApi
        .balances(ctx, { warehouse_id: warehouseId, q, by: byLot ? "lot" : "product", only_in_stock: byLot })
        .then(setRows)
        .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
    }, 250);
    return () => clearTimeout(timer);
  }, [ctx, warehouseId, q, byLot, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;

  const total = (rows ?? []).reduce((sum, r) => sum + r.stock_value, 0);

  return (
    <>
      <StockNav user={ctx.user} />
      <h1>{t("overview.title")}</h1>
      <p className="muted">{t("overview.intro")}</p>

      <div className="filters">
        <label>
          {t("warehouse")}
          <WarehouseSelect id="wh" warehouses={warehouses} value={warehouseId} onChange={setWarehouseId} allowAll />
        </label>
        <label>
          {t("search")}
          <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("searchPlaceholder")} />
        </label>
        <label className="checkbox">
          <input type="checkbox" checked={byLot} onChange={(e) => setByLot(e.target.checked)} />
          {t("overview.byLot")}
        </label>
      </div>

      {warehouses.length === 0 && rows !== null && <p className="muted">{t("noWarehouse")}</p>}
      {error && (
        <p role="alert" className="form-error">
          {error}
        </p>
      )}
      {rows === null ? (
        <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("overview.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("product")}</th>
                <th>{t("warehouse")}</th>
                {byLot && <th>{t("lot")}</th>}
                <th>{byLot ? t("expiry") : t("overview.nextExpiry")}</th>
                <th className="num">{t("overview.physical")}</th>
                <th className="num">{t("overview.available")}</th>
                <th className="num">{t("overview.value")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((r) => {
                const expiry = byLot ? r.lot?.expiry_date : r.next_expiry;
                return (
                  <tr key={`${r.warehouse.id}-${r.product.id}-${r.lot?.id ?? ""}`}>
                    <td>
                      <strong>{r.product.name}</strong>
                      <div className="muted small">{r.product.code}</div>
                    </td>
                    <td>{r.warehouse.code}</td>
                    {byLot && (
                      <td>
                        {r.lot?.lot_number === "SANS-LOT" ? t("noLot") : r.lot?.lot_number}
                        {r.lot && r.lot.status !== "LIBERE" && <span className="badge warn"> {t(`lotStatus.${r.lot.status}` as "lotStatus.LIBERE")}</span>}
                      </td>
                    )}
                    <td>{expiry ? format.dateTime(new Date(`${expiry}T00:00:00`), "short") : "—"}</td>
                    <td className="num">
                      {format.number(r.qty_physical, "quantity")} <span className="muted small">{r.product.unit_code}</span>
                    </td>
                    <td className="num">
                      {format.number(r.qty_available, "quantity")}
                      {r.alert && <span className={`badge ${r.alert === "CRITIQUE" ? "danger" : "warn"}`}>{t(`alert.${r.alert}`)}</span>}
                    </td>
                    <td className="num">{format.number(r.stock_value, "usd")}</td>
                  </tr>
                );
              })}
            </tbody>
            <tfoot>
              <tr>
                <td colSpan={byLot ? 6 : 5}>{t("overview.totalValue")}</td>
                <td className="num">
                  <strong>{format.number(total, "usd")}</strong>
                </td>
              </tr>
            </tfoot>
          </table>
        </div>
      )}
    </>
  );
}
