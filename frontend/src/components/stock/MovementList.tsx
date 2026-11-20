"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { ApiError } from "@/lib/auth";
import { MOVEMENT_TYPES, stockApi, type Movement, type Warehouse } from "@/lib/stock";
import { useSession } from "../useSession";
import { StockNav } from "./StockNav";
import { WarehouseSelect } from "./WarehouseSelect";

/** Fiche de stock : entrées, sorties et annulations, avec filtres (US-406). */
export function MovementList() {
  const t = useTranslations("Stock");
  const format = useFormatter();
  const ctx = useSession();
  const [warehouses, setWarehouses] = useState<Warehouse[]>([]);
  const [warehouseId, setWarehouseId] = useState<number | "">("");
  const [type, setType] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [rows, setRows] = useState<Movement[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [reversing, setReversing] = useState<Movement | null>(null);
  const [reason, setReason] = useState("");
  const [pending, setPending] = useState(false);
  const [reload, setReload] = useState(0);

  useEffect(() => {
    if (!ctx) return;
    stockApi.warehouses(ctx).then(setWarehouses).catch(() => setWarehouses([]));
  }, [ctx]);

  useEffect(() => {
    if (!ctx) return;
    setError(null);
    stockApi
      .movements(ctx, { warehouse_id: warehouseId, type, from, to })
      .then((r) => {
        setRows(r.data);
        setCursor(r.next_cursor);
      })
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, warehouseId, type, from, to, reload, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;

  // Type inconnu de cette version de l'interface : on affiche son code.
  const typeLabel = (code: string) => (t.has(`types.${code}` as "types.RECEPTION") ? t(`types.${code}` as "types.RECEPTION") : code);

  const canReverse = (m: Movement) =>
    m.movement_type !== "ANNULATION" && m.reversed_by_id === null && !!warehouses.find((w) => w.id === m.warehouse.id)?.can.reverse;

  async function loadMore() {
    if (!ctx || !cursor) return;
    const r = await stockApi.movements(ctx, { warehouse_id: warehouseId, type, from, to, cursor });
    setRows((prev) => [...(prev ?? []), ...r.data]);
    setCursor(r.next_cursor);
  }

  async function onReverse(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!ctx || !reversing) return;
    setPending(true);
    setError(null);
    try {
      await stockApi.reverse(ctx, reversing.id, reason.trim());
      setReversing(null);
      setReason("");
      setReload((n) => n + 1);
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    } finally {
      setPending(false);
    }
  }

  return (
    <>
      <StockNav user={ctx.user} />
      <h1>{t("movements.title")}</h1>

      <div className="filters">
        <label>
          {t("warehouse")}
          <WarehouseSelect id="wh" warehouses={warehouses} value={warehouseId} onChange={setWarehouseId} allowAll />
        </label>
        <label>
          {t("movements.type")}
          <select value={type} onChange={(e) => setType(e.target.value)}>
            <option value="">{t("movements.allTypes")}</option>
            {MOVEMENT_TYPES.map((m) => (
              <option key={m} value={m}>{t(`types.${m}`)}</option>
            ))}
          </select>
        </label>
        <label>
          {t("movements.from")}
          <input type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
        </label>
        <label>
          {t("movements.to")}
          <input type="date" value={to} onChange={(e) => setTo(e.target.value)} />
        </label>
      </div>

      {error && <p role="alert" className="form-error">{error}</p>}

      {reversing && (
        <form className="card form-grid" onSubmit={onReverse}>
          <h2>{t("movements.reverseTitle", { id: reversing.id })}</h2>
          <p className="muted">
            {typeLabel(reversing.movement_type)} · {reversing.product.name} · {format.number(reversing.quantity, "quantity")} {reversing.product.unit_code}
          </p>
          <label>
            {t("movements.reverseReason")}
            <input required minLength={3} value={reason} onChange={(e) => setReason(e.target.value)} />
          </label>
          <div className="actions">
            <button type="submit" disabled={pending || reason.trim().length < 3}>{t("movements.reverseConfirm")}</button>
            <button type="button" className="secondary" onClick={() => setReversing(null)}>{t("cancel")}</button>
          </div>
        </form>
      )}

      {rows === null ? (
        <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("movements.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("movements.date")}</th>
                <th>{t("movements.type")}</th>
                <th>{t("product")}</th>
                <th>{t("lot")}</th>
                <th className="num">{t("quantity")}</th>
                <th>{t("warehouse")}</th>
                <th>{t("movements.by")}</th>
                <th>{t("reason")}</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {rows.map((m) => (
                <tr key={m.id} className={m.reversed_by_id ? "inactive" : undefined}>
                  <td>{format.dateTime(new Date(m.occurred_at), "withTime")}</td>
                  <td>
                    {typeLabel(m.movement_type)}
                    {m.reversed_by_id && <span className="badge warn">{t("movements.reversed")}</span>}
                  </td>
                  <td>
                    {m.product.name}
                    <div className="muted small">{m.product.code}</div>
                  </td>
                  <td>{m.lot.lot_number === "SANS-LOT" ? t("noLot") : m.lot.lot_number}</td>
                  <td className={`num ${m.direction > 0 ? "in" : "out"}`}>
                    {m.direction > 0 ? "+" : "−"}
                    {format.number(m.quantity, "quantity")} <span className="muted small">{m.product.unit_code}</span>
                  </td>
                  <td>{m.warehouse.code}</td>
                  <td>{m.performed_by.full_name}</td>
                  <td className="small">{m.reason ?? "—"}</td>
                  <td>
                    {canReverse(m) && (
                      <button type="button" className="secondary small" onClick={() => { setReason(""); setReversing(m); }}>
                        {t("movements.reverse")}
                      </button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {cursor && <button type="button" className="secondary" onClick={loadMore}>{t("loadMore")}</button>}
    </>
  );
}
