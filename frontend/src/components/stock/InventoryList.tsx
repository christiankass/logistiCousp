"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState, type FormEvent } from "react";
import { useRouter } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { INVENTORY_STATUSES, INVENTORY_TYPES, inventoryApi, type InventoryOptions, type InventoryStatus, type InventorySummary, type InventoryType } from "@/lib/stockops";
import { toDate } from "@/lib/date";
import {
  Alerts,
  Badge,
  Button,
  ButtonGroup,
  Checkbox,
  CheckField,
  Disclosure,
  Field,
  Fieldset,
  FilterBar,
  FormGrid,
  Input,
  Legend,
  PageTitle,
  Select,
  Table,
  Td,
  TextLink,
  Th,
  type Tone,
  Tr,
} from "../ui";
import { useSession } from "../useSession";
import { StockNav } from "./StockNav";

const tone: Partial<Record<InventoryStatus, Tone>> = { A_VALIDER: "warn", VALIDE: "ok", COMPTAGE: "warn" };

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

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;

  return (
    <>
      <StockNav user={ctx.user} />
      <PageTitle>{t("inventories.title")}</PageTitle>
      <p className="text-muted">{t("inventories.intro")}</p>
      {canOpen && <OpenInventory />}
      <FilterBar>
        <Field>
          {t("statusFilter")}
          <Select value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="OPEN">{t("inventories.inProgress")}</option>
            <option value="">{t("allStatuses")}</option>
            {INVENTORY_STATUSES.map((s) => (
              <option key={s} value={s}>
                {t(`inventoryStatus.${s}`)}
              </option>
            ))}
          </Select>
        </Field>
      </FilterBar>
      <Alerts error={error} />
      {rows === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("inventories.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("inventories.number")}</Th>
              <Th>{t("inventories.type")}</Th>
              <Th>{t("warehouse")}</Th>
              <Th>{t("status")}</Th>
              <Th>{t("inventories.openedBy")}</Th>
              <Th>{t("inventories.started")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((i) => (
              <Tr key={i.id}>
                <Td>
                  <TextLink href={`/stock/inventories/${i.id}`}>{i.number}</TextLink>
                </Td>
                <Td>{t(`inventoryType.${i.inventory_type}`)}</Td>
                <Td>{i.warehouse.code}</Td>
                <Td>
                  <InventoryBadge status={i.status} />
                </Td>
                <Td>{i.created_by}</Td>
                <Td>{format.dateTime(toDate(i.started_at), "short")}</Td>
              </Tr>
            ))}
          </tbody>
        </Table>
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
    <Disclosure title={t("inventories.open")}>
      <FormGrid onSubmit={submit}>
        <div className="col-span-full empty:hidden">
          <Alerts error={error} />
        </div>
        <Field>
          {t("warehouse")}
          <Select value={warehouse} onChange={(e) => { setWarehouse(e.target.value); setProducts([]); }}>
            {options.warehouses.map((w) => (
              <option key={w.id} value={w.id}>
                {w.code} – {w.name}
              </option>
            ))}
          </Select>
        </Field>
        <Field>
          {t("inventories.type")}
          <Select value={type} onChange={(e) => setType(e.target.value as InventoryType)}>
            {INVENTORY_TYPES.map((ty) => (
              <option key={ty} value={ty}>
                {t(`inventoryType.${ty}`)}
              </option>
            ))}
          </Select>
        </Field>
        <p className="col-span-full text-sm text-muted">{t(`inventoryTypeHint.${type}`)}</p>
        {chosen?.open_inventory && <p className="col-span-full text-sm text-danger">{t("inventories.alreadyOpen", { number: chosen.open_inventory })}</p>}
        {type !== "COMPLET" && (
          <Fieldset>
            <Legend>{type === "CIBLE" ? t("inventories.products") : t("inventories.productsOptional")}</Legend>
            <div className="grid gap-x-4 gap-y-2 sm:grid-cols-2 lg:grid-cols-3">
              {available.map((p) => (
                <CheckField key={p.id}>
                  <Checkbox checked={products.includes(p.id)}
                    onChange={(e) => setProducts((list) => (e.target.checked ? [...list, p.id] : list.filter((x) => x !== p.id)))} />{" "}
                  {p.code} · {p.name}
                </CheckField>
              ))}
            </div>
          </Fieldset>
        )}
        <Field className="col-span-full">
          {t("notes")}
          <Input value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={1000} />
        </Field>
        <ButtonGroup className="col-span-full">
          <Button type="submit" disabled={pending || !warehouse || !!chosen?.open_inventory || (type === "CIBLE" && products.length === 0)}>
            {pending ? t("sending") : t("inventories.openSubmit")}
          </Button>
        </ButtonGroup>
      </FormGrid>
    </Disclosure>
  );
}
