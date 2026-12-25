"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { stockApi, type Balance, type Warehouse } from "@/lib/stock";
import { Alert, Badge, Checkbox, CheckField, Field, FilterBar, Input, PageTitle, Table, Td, Th, Tr } from "../ui";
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

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;

  const total = (rows ?? []).reduce((sum, r) => sum + r.stock_value, 0);

  return (
    <>
      <StockNav user={ctx.user} />
      <PageTitle>{t("overview.title")}</PageTitle>
      <p className="text-muted">{t("overview.intro")}</p>

      <FilterBar>
        <Field>
          {t("warehouse")}
          <WarehouseSelect id="wh" warehouses={warehouses} value={warehouseId} onChange={setWarehouseId} allowAll />
        </Field>
        <Field>
          {t("search")}
          <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("searchPlaceholder")} />
        </Field>
        <CheckField>
          <Checkbox checked={byLot} onChange={(e) => setByLot(e.target.checked)} />
          {t("overview.byLot")}
        </CheckField>
      </FilterBar>

      {warehouses.length === 0 && rows !== null && <p className="text-muted">{t("noWarehouse")}</p>}
      {error && (
        <Alert role="alert" tone="danger">
          {error}
        </Alert>
      )}
      {rows === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("overview.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("product")}</Th>
              <Th>{t("warehouse")}</Th>
              {byLot && <Th>{t("lot")}</Th>}
              <Th>{byLot ? t("expiry") : t("overview.nextExpiry")}</Th>
              <Th align="right">{t("overview.physical")}</Th>
              <Th align="right">{t("overview.available")}</Th>
              <Th align="right">{t("overview.value")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((r) => {
              const expiry = byLot ? r.lot?.expiry_date : r.next_expiry;
              return (
                <Tr key={`${r.warehouse.id}-${r.product.id}-${r.lot?.id ?? ""}`}>
                  <Td>
                    <strong>{r.product.name}</strong>
                    <div className="text-xs text-muted">{r.product.code}</div>
                  </Td>
                  <Td>{r.warehouse.code}</Td>
                  {byLot && (
                    <Td>
                      {r.lot?.lot_number === "SANS-LOT" ? t("noLot") : r.lot?.lot_number}
                      {r.lot && r.lot.status !== "LIBERE" && <Badge tone="warn"> {t(`lotStatus.${r.lot.status}` as "lotStatus.LIBERE")}</Badge>}
                    </Td>
                  )}
                  <Td>{expiry ? format.dateTime(new Date(`${expiry}T00:00:00`), "short") : "—"}</Td>
                  <Td align="right">
                    {format.number(r.qty_physical, "quantity")} <span className="text-xs text-muted">{r.product.unit_code}</span>
                  </Td>
                  <Td align="right">
                    {format.number(r.qty_available, "quantity")}
                    {r.alert && <Badge className="ml-1.5" tone={r.alert === "CRITIQUE" ? "danger" : "warn"}>{t(`alert.${r.alert}`)}</Badge>}
                  </Td>
                  <Td align="right">{format.number(r.stock_value, "usd")}</Td>
                </Tr>
              );
            })}
          </tbody>
          <tfoot>
            <Tr>
              <Td colSpan={byLot ? 6 : 5}>{t("overview.totalValue")}</Td>
              <Td align="right">
                <strong>{format.number(total, "usd")}</strong>
              </Td>
            </Tr>
          </tfoot>
        </Table>
      )}
    </>
  );
}
