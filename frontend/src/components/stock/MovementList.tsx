"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { ApiError } from "@/lib/auth";
import { MOVEMENT_TYPES, stockApi, type Movement, type Warehouse } from "@/lib/stock";
import { Alert, Badge, Button, ButtonGroup, Field, FilterBar, FormGrid, Input, PageTitle, SectionTitle, Select, Table, Td, Th, Tr } from "../ui";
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

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;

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
      <PageTitle>{t("movements.title")}</PageTitle>

      <FilterBar>
        <Field>
          {t("warehouse")}
          <WarehouseSelect id="wh" warehouses={warehouses} value={warehouseId} onChange={setWarehouseId} allowAll />
        </Field>
        <Field>
          {t("movements.type")}
          <Select value={type} onChange={(e) => setType(e.target.value)}>
            <option value="">{t("movements.allTypes")}</option>
            {MOVEMENT_TYPES.map((m) => (
              <option key={m} value={m}>{t(`types.${m}`)}</option>
            ))}
          </Select>
        </Field>
        <Field>
          {t("movements.from")}
          <Input type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
        </Field>
        <Field>
          {t("movements.to")}
          <Input type="date" value={to} onChange={(e) => setTo(e.target.value)} />
        </Field>
      </FilterBar>

      {error && <Alert role="alert" tone="danger">{error}</Alert>}

      {reversing && (
        <FormGrid card onSubmit={onReverse}>
          <SectionTitle>{t("movements.reverseTitle", { id: reversing.id })}</SectionTitle>
          <p className="text-muted">
            {typeLabel(reversing.movement_type)} · {reversing.product.name} · {format.number(reversing.quantity, "quantity")} {reversing.product.unit_code}
          </p>
          <Field>
            {t("movements.reverseReason")}
            <Input required minLength={3} value={reason} onChange={(e) => setReason(e.target.value)} />
          </Field>
          <ButtonGroup>
            <Button type="submit" disabled={pending || reason.trim().length < 3}>{t("movements.reverseConfirm")}</Button>
            <Button type="button" variant="secondary" onClick={() => setReversing(null)}>{t("cancel")}</Button>
          </ButtonGroup>
        </FormGrid>
      )}

      {rows === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("movements.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("movements.date")}</Th>
              <Th>{t("movements.type")}</Th>
              <Th>{t("product")}</Th>
              <Th>{t("lot")}</Th>
              <Th align="right">{t("quantity")}</Th>
              <Th>{t("warehouse")}</Th>
              <Th>{t("movements.by")}</Th>
              <Th>{t("reason")}</Th>
              <Th />
            </Tr>
          </thead>
          <tbody>
            {rows.map((m) => (
              <Tr key={m.id} dimmed={!!m.reversed_by_id}>
                <Td>{format.dateTime(new Date(m.occurred_at), "withTime")}</Td>
                <Td>
                  {typeLabel(m.movement_type)}
                  {m.reversed_by_id && <Badge tone="warn">{t("movements.reversed")}</Badge>}
                </Td>
                <Td>
                  {m.product.name}
                  <div className="text-xs text-muted">{m.product.code}</div>
                </Td>
                <Td>{m.lot.lot_number === "SANS-LOT" ? t("noLot") : m.lot.lot_number}</Td>
                <Td align="right" className={m.direction > 0 ? "text-success" : "text-danger"}>
                  {m.direction > 0 ? "+" : "−"}
                  {format.number(m.quantity, "quantity")} <span className="text-xs text-muted">{m.product.unit_code}</span>
                </Td>
                <Td>{m.warehouse.code}</Td>
                <Td>{m.performed_by.full_name}</Td>
                <Td className="text-xs">{m.reason ?? "—"}</Td>
                <Td>
                  {canReverse(m) && (
                    <Button type="button" variant="secondary" size="sm" onClick={() => { setReason(""); setReversing(m); }}>
                      {t("movements.reverse")}
                    </Button>
                  )}
                </Td>
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
      {cursor && <Button type="button" variant="secondary" onClick={loadMore}>{t("loadMore")}</Button>}
    </>
  );
}
