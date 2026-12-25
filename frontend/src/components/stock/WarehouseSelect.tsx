"use client";

import { useTranslations } from "next-intl";
import type { Warehouse } from "@/lib/stock";
import { Select } from "../ui";

type Props = {
  id: string;
  warehouses: Warehouse[];
  value: number | "";
  onChange: (value: number | "") => void;
  allowAll?: boolean;
};

export function WarehouseSelect({ id, warehouses, value, onChange, allowAll = false }: Props) {
  const t = useTranslations("Stock");
  return (
    <Select id={id} value={value} onChange={(e) => onChange(e.target.value === "" ? "" : Number(e.target.value))}>
      {allowAll ? <option value="">{t("allWarehouses")}</option> : <option value="">{t("chooseWarehouse")}</option>}
      {warehouses.map((w) => (
        <option key={w.id} value={w.id}>
          {w.organization.code} · {w.code} – {w.name} ({w.province.name})
        </option>
      ))}
    </Select>
  );
}
