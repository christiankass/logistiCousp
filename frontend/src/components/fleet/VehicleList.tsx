"use client";

import { useTranslations } from "next-intl";
import { useCallback, useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { fleetApi, type FleetOptions, type Vehicle } from "@/lib/fleet";
import {
  Alerts,
  Badge,
  Button,
  ButtonGroup,
  Field,
  FilterBar,
  FormGrid,
  Input,
  PageTitle,
  SectionTitle,
  Select,
  Table,
  Td,
  TextLink,
  Th,
  Tr,
} from "../ui";
import { useSession } from "../useSession";
import { FleetNav, VehicleBadge } from "./FleetNav";

const blank = { plate_number: "", home_site_id: "", brand: "", model: "", vehicle_type: "4X4", fuel_type: "DIESEL", tank_capacity_l: "", current_odometer_km: "" };

/** Véhicules de vos sites et état de leurs documents (RG-44). */
export function VehicleList() {
  const t = useTranslations("Fleet");
  const ctx = useSession();
  const [q, setQ] = useState("");
  const [rows, setRows] = useState<Vehicle[] | null>(null);
  const [canManage, setCanManage] = useState(false);
  const [options, setOptions] = useState<FleetOptions | null>(null);
  const [form, setForm] = useState<typeof blank | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const load = useCallback(() => {
    if (!ctx) return;
    fleetApi
      .vehicles(ctx, { q: q.trim() })
      .then((r) => {
        setRows(r.data);
        setCanManage(r.can.manage);
      })
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, q, t]);

  useEffect(() => {
    const timer = setTimeout(load, q ? 300 : 0);
    return () => clearTimeout(timer);
  }, [load, q]);
  useEffect(() => {
    if (ctx) fleetApi.options(ctx).then(setOptions).catch(() => undefined);
  }, [ctx]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;
  const sites = options?.sites.filter((s) => s.manage) ?? [];

  async function save() {
    if (!form) return;
    setError(null);
    try {
      const saved = await fleetApi.createVehicle(session, {
        plate_number: form.plate_number, home_site_id: Number(form.home_site_id || sites[0]?.id), brand: form.brand || null, model: form.model || null,
        vehicle_type: form.vehicle_type, fuel_type: form.fuel_type, tank_capacity_l: form.tank_capacity_l ? Number(form.tank_capacity_l) : null,
        current_odometer_km: form.current_odometer_km ? Number(form.current_odometer_km) : 0,
      });
      setNotice(t("vehicles.saved", { plate: saved.plate_number }));
      setForm(null);
      load();
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    }
  }
  const set = (key: keyof typeof blank) => (e: { target: { value: string } }) => setForm((f) => (f ? { ...f, [key]: e.target.value } : f));

  return (
    <>
      <FleetNav user={session.user} current="vehicles" />
      <PageTitle>{t("vehicles.title")}</PageTitle>
      <p className="text-muted">{t("vehicles.intro")}</p>
      <FilterBar>
        <Field>
          {t("list.search")}
          <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t("vehicles.searchPlaceholder")} />
        </Field>
        {canManage && !form && (
          <Button type="button" onClick={() => setForm({ ...blank })}>
            {t("vehicles.new")}
          </Button>
        )}
      </FilterBar>
      <Alerts notice={notice} error={error} />
      {form && (
        <FormGrid
          card
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          <SectionTitle className="col-span-full">{t("vehicles.new")}</SectionTitle>
          <Field>
            {t("vehicles.plate")}
            <Input required minLength={3} value={form.plate_number} onChange={set("plate_number")} />
          </Field>
          <Field>
            {t("vehicles.site")}
            <Select value={form.home_site_id || String(sites[0]?.id ?? "")} onChange={set("home_site_id")}>
              {sites.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.code} – {s.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("vehicles.type")}
            <Select value={form.vehicle_type} onChange={set("vehicle_type")}>
              {(options?.vehicle_types ?? []).map((v) => (
                <option key={v} value={v}>
                  {t(`vehicleType.${v}`)}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("vehicles.fuelType")}
            <Select value={form.fuel_type} onChange={set("fuel_type")}>
              {(options?.fuel_types ?? []).map((v) => (
                <option key={v} value={v}>
                  {t(`fuelType.${v}`)}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("vehicles.brand")}
            <Input value={form.brand} onChange={set("brand")} />
          </Field>
          <Field>
            {t("vehicles.model")}
            <Input value={form.model} onChange={set("model")} />
          </Field>
          <Field>
            {t("vehicles.tank")}
            <Input type="number" min={1} value={form.tank_capacity_l} onChange={set("tank_capacity_l")} />
          </Field>
          <Field>
            {t("vehicles.odometer")}
            <Input type="number" min={0} value={form.current_odometer_km} onChange={set("current_odometer_km")} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit">{t("vehicles.save")}</Button>
            <Button type="button" variant="secondary" onClick={() => setForm(null)}>
              {t("vehicles.cancel")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
      {rows === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("vehicles.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("vehicles.plate")}</Th>
              <Th>{t("vehicles.type")}</Th>
              <Th align="right">{t("vehicles.odometer")}</Th>
              <Th>{t("vehicles.documents")}</Th>
            </Tr>
          </thead>
          <tbody>
            {rows.map((v) => (
              <Tr key={v.id}>
                <Td>
                  <TextLink href={`/fleet/vehicles/${v.id}`}>
                    <strong>{v.plate_number}</strong>
                  </TextLink>
                  <div>
                    <VehicleBadge status={v.status} />
                  </div>
                </Td>
                <Td>
                  {[v.brand, v.model].filter(Boolean).join(" ")}
                  <div className="text-xs text-muted">
                    {t(`vehicleType.${v.vehicle_type}`)} · {v.site.code}
                  </div>
                </Td>
                <Td align="right">{v.current_odometer_km.toLocaleString(session.locale)} km</Td>
                <Td>
                  {v.missing_documents.length === 0 ? (
                    <Badge tone="ok">{t("vehicles.ok")}</Badge>
                  ) : (
                    <Badge tone="danger">{t("vehicles.missing", { list: v.missing_documents.map((d) => t(`documentType.${d}`)).join(", ") })}</Badge>
                  )}
                </Td>
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
    </>
  );
}
