"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useCallback, useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { fleetApi, type Driver, type FleetOptions } from "@/lib/fleet";
import { toDate } from "@/lib/date";
import {
  Alerts,
  Badge,
  Button,
  ButtonGroup,
  Checkbox,
  CheckField,
  Field,
  FormGrid,
  Input,
  PageTitle,
  SectionTitle,
  Select,
  Table,
  Td,
  Th,
  Tr,
} from "../ui";
import { useSession } from "../useSession";
import { FleetNav } from "./FleetNav";

type Form = { id: number | null; organization_id: string; full_name: string; license_number: string; license_categories: string; license_valid_to: string; user_id: string; is_active: boolean };

/** Chauffeurs : permis, validité, compte SIGLS rattaché. */
export function DriverList() {
  const t = useTranslations("Fleet");
  const format = useFormatter();
  const ctx = useSession();
  const [rows, setRows] = useState<Driver[] | null>(null);
  const [canManage, setCanManage] = useState(false);
  const [options, setOptions] = useState<FleetOptions | null>(null);
  const [form, setForm] = useState<Form | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const load = useCallback(() => {
    if (!ctx) return;
    fleetApi
      .drivers(ctx)
      .then((r) => {
        setRows(r.data);
        setCanManage(r.can.manage);
      })
      .catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, t]);
  useEffect(load, [load]);
  useEffect(() => {
    if (ctx) fleetApi.options(ctx).then(setOptions).catch(() => undefined);
  }, [ctx]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;
  const orgs = options?.organizations ?? [];

  async function save() {
    if (!form) return;
    setError(null);
    const body = {
      full_name: form.full_name, license_number: form.license_number, license_categories: form.license_categories,
      license_valid_to: form.license_valid_to, user_id: form.user_id ? Number(form.user_id) : null, is_active: form.is_active,
    };
    try {
      if (form.id === null) {
        await fleetApi.createDriver(session, { ...body, organization_id: Number(form.organization_id || orgs[0]?.id) });
      } else {
        await fleetApi.updateDriver(session, form.id, body);
      }
      setNotice(t("drivers.saved"));
      setForm(null);
      load();
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    }
  }
  const set = (key: keyof Form) => (e: { target: { value: string } }) => setForm((f) => (f ? { ...f, [key]: e.target.value } : f));

  return (
    <>
      <FleetNav user={session.user} current="drivers" />
      <PageTitle>{t("drivers.title")}</PageTitle>
      <p className="text-muted">{t("drivers.intro")}</p>
      {canManage && !form && (
        <p>
          <Button type="button" onClick={() => setForm({ id: null, organization_id: "", full_name: "", license_number: "", license_categories: "B", license_valid_to: "", user_id: "", is_active: true })}>
            {t("drivers.new")}
          </Button>
        </p>
      )}
      <Alerts notice={notice} error={error} />
      {form && (
        <FormGrid
          card
          onSubmit={(e) => {
            e.preventDefault();
            void save();
          }}
        >
          <SectionTitle className="col-span-full">{form.id === null ? t("drivers.new") : t("drivers.edit")}</SectionTitle>
          {form.id === null && orgs.length > 1 && (
            <Field>
              {t("drivers.organization")}
              <Select value={form.organization_id} onChange={set("organization_id")}>
                {orgs.map((o) => (
                  <option key={o.id} value={o.id}>
                    {o.code}
                  </option>
                ))}
              </Select>
            </Field>
          )}
          <Field>
            {t("drivers.name")}
            <Input required minLength={3} value={form.full_name} onChange={set("full_name")} />
          </Field>
          <Field>
            {t("drivers.license")}
            <Input required minLength={3} value={form.license_number} onChange={set("license_number")} />
          </Field>
          <Field>
            {t("drivers.categories")}
            <Input required value={form.license_categories} onChange={set("license_categories")} />
          </Field>
          <Field>
            {t("drivers.validTo")}
            <Input type="date" required value={form.license_valid_to} onChange={set("license_valid_to")} />
          </Field>
          <Field>
            {t("drivers.account")}
            <Select value={form.user_id} onChange={set("user_id")}>
              <option value="">{t("drivers.noAccount")}</option>
              {(options?.users ?? []).map((u) => (
                <option key={u.id} value={u.id}>
                  {u.full_name}
                </option>
              ))}
            </Select>
          </Field>
          {form.id !== null && (
            <CheckField>
              <Checkbox checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })} />
              {t("drivers.active")}
            </CheckField>
          )}
          <ButtonGroup className="col-span-full">
            <Button type="submit">{t("drivers.save")}</Button>
            <Button type="button" variant="secondary" onClick={() => setForm(null)}>
              {t("drivers.cancel")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
      {rows === null ? (
        <p className="text-muted">{t("loading")}</p>
      ) : rows.length === 0 ? (
        <p className="text-muted">{t("drivers.empty")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("drivers.name")}</Th>
              <Th>{t("drivers.license")}</Th>
              <Th>{t("drivers.validTo")}</Th>
              <Th>{t("drivers.account")}</Th>
              {canManage && <Th />}
            </Tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <Tr key={r.id} dimmed={!r.is_active}>
                <Td>
                  <strong>{r.full_name}</strong> {!r.is_active && <Badge>{t("drivers.inactive")}</Badge>}
                </Td>
                <Td>
                  {r.license_number}
                  <div className="text-xs text-muted">{r.license_categories}</div>
                </Td>
                <Td>
                  {format.dateTime(toDate(r.license_valid_to), "short")}
                  {r.license_expired && <Badge tone="danger">{t("drivers.expired")}</Badge>}
                </Td>
                <Td>{r.email ?? t("drivers.noAccount")}</Td>
                {canManage && (
                  <Td>
                    <Button
                      type="button"
                      variant="secondary" size="sm"
                      onClick={() => setForm({
                        id: r.id, organization_id: String(r.organization_id), full_name: r.full_name, license_number: r.license_number,
                        license_categories: r.license_categories, license_valid_to: r.license_valid_to, user_id: r.user_id ? String(r.user_id) : "", is_active: r.is_active,
                      })}
                    >
                      {t("drivers.edit")}
                    </Button>
                  </Td>
                )}
              </Tr>
            ))}
          </tbody>
        </Table>
      )}
    </>
  );
}
