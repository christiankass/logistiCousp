"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { Link, useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { INVENTORY_STATUSES, INVENTORY_TYPES, inventoryApi, type InventoryOptions, type InventoryStatus, type InventorySummary, type InventoryType } from "@/lib/stockops";
import { Alerts, Badge, toDate } from "../common/ui";
import { useSession } from "../useSession";
import { StockNav } from "./StockNav";

const tone: Partial<Record<InventoryStatus, string>> = { A_VALIDER: "warn", VALIDE: "ok", COMPTAGE: "warn" };

export function InventoryBadge({ status }: { status: InventoryStatus }) {
  const t = useTranslations("StockOps.inventoryStatus");
  return <Badge tone={tone[status]}>{t(status)}</Badge>;
}

/** Inventaires : en cours d'abord, ouverture d'un nouvel inventaire (US-701). */
export function InventoryList() {
  const t = useTranslations("StockOps");
  const format = useFormatter();
  const ctx = useSession();
  const [status, setStatus] = useState("OPEN");
  const [rows, setRows] = useState<InventorySummary[] | null>(null);
  const [canOpen, setCanOpen] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!ctx) return;
    inventoryApi
      .list(ctx, { status })
      .then((r) => {
        setRows(r.data);
        setCanOpen(r.can.open);
      })
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, status, t]);

  if (!ctx) return <p className="muted">{t("loading")}</p>;

  return (
    <>
      <StockNav user={ctx.user} />
      <h1>{t("inventories.title")}</h1>
      <p className="muted">{t("inventories.intro")}</p>
      {canOpen && <OpenInventory />}
      <div className="filters">
        <label>
          {t("statusFilter")}
          <select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="OPEN">{t("inventories.inProgress")}</option>
            <option value="">{t("allStatuses")}</option>
            {INVENTORY_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`inventoryStatus.${s}`)}
              </option>
            ))}
          </select>
        </label>
      </div>
      <Alerts error={error} />
      {rows === null ? (
        <p className="muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="muted">{t("inventories.empty")}</p>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>{t("inventories.number")}</th>
                <th>{t("inventories.type")}</th>
                <th>{t("warehouse")}</th>
                <th>{t("status")}</th>
                <th>{t("inventories.openedBy")}</th>
                <th>{t("inventories.started")}</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((i) => (
                <tr key={i.id}>
                  <td>
                    <Link href={`/stock/inventories/${i.id}`}>{i.number}</Link>
                  </td>
                  <td>{t(`inventoryType.${i.inventory_type}`)}</td>
                  <td>{i.warehouse.code}</td>
                  <td>
                    <InventoryBadge status={i.status} />
                  </td>
                  <td>{i.created_by}</td>
                  <td>{format.dateTime(toDate(i.started_at), "short")}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}

function OpenInventory() {
  const t = useTranslations("StockOps");
  const ctx = useSession();
  const router = useRouter();
  const [options, setOptions] = useState<InventoryOptions | null>(null);
  const [warehouse, setWarehouse] = useState("");
  const [type, setType] = useState<InventoryType>("CIBLE");
  const [products, setProducts] = useState<number[]>([]);
  const [notes, setNotes] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    inventoryApi.options(ctx).then((o) => {
      setOptions(o);
      setWarehouse(String(o.warehouses.find((w) => !w.open_inventory)?.id ?? o.warehouses[0]?.id ?? ""));
    }).catch(() => undefined);
  }, [ctx]);

  if (!ctx || !options) return null;
  const session = ctx;
  const chosen = options.warehouses.find((w) => w.id === Number(warehouse));
  const available = options.products.filter((p) => p.warehouse_id === Number(warehouse));

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setPending(true);
    setError(null);
    try {
      const created = await inventoryApi.open(session, {
        warehouse_id: Number(warehouse), inventory_type: type, product_ids: type === "COMPLET" ? undefined : products, notes: notes || undefined,
      });
      router.push(`/stock/inventories/${created.id}`);
    } catch (err) {
      setError(err instanceof ApiError ? err.userMessage : t("networkError"));
      setPending(false);
    }
  };

  return (
    <details className="card">
      <summary>{t("inventories.open")}</summary>
      <form className="form-grid" onSubmit={submit}>
        <div className="wide">
          <Alerts error={error} />
        </div>
        <label>
          {t("warehouse")}
          <select value={warehouse} onChange={(e) => { setWarehouse(e.target.value); setProducts([]); }}>
            {options.warehouses.map((w) => (
              <option key={w.id} value={w.id}>
                {w.code} – {w.name}
              </option>
            ))}
          </select>
        </label>
        <label>
          {t("inventories.type")}
          <select value={type} onChange={(e) => setType(e.target.value as InventoryType)}>
            {INVENTORY_TYPES.map((ty) => (
              <option key={ty} value={ty}>
                {t(`inventoryType.${ty}`)}
              </option>
            ))}
          </select>
        </label>
        <p className="wide small muted">{t(`inventoryTypeHint.${type}`)}</p>
        {chosen?.open_inventory && <p className="wide small alert-text">{t("inventories.alreadyOpen", { number: chosen.open_inventory })}</p>}
        {type !== "COMPLET" && (
          <fieldset className="wide">
            <legend>{type === "CIBLE" ? t("inventories.products") : t("inventories.productsOptional")}</legend>
            <div className="checklist">
              {available.map((p) => (
                <label key={p.id} className="checkbox">
                  <input type="checkbox" checked={products.includes(p.id)}
                    onChange={(e) => setProducts((list) => (e.target.checked ? [...list, p.id] : list.filter((x) => x !== p.id)))} />{" "}
                  {p.code} · {p.name}
                </label>
              ))}
            </div>
          </fieldset>
        )}
        <label className="wide">
          {t("notes")}
          <input value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={1000} />
        </label>
        <div className="wide">
          <button type="submit" disabled={pending || !warehouse || !!chosen?.open_inventory || (type === "CIBLE" && products.length === 0)}>
            {pending ? t("sending") : t("inventories.openSubmit")}
          </button>
        </div>
      </form>
    </details>
  );
}
