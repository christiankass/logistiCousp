"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { fleetApi, type MissionDetail as Detail } from "@/lib/fleet";
import { parseNumber } from "@/lib/procurement";
import {
  Alerts,
  Button,
  ButtonGroup,
  Card,
  Fact,
  Facts,
  Field,
  FormGrid,
  Input,
  List,
  PageTitle,
  SectionTitle,
  Select,
  SubTitle,
  TextLink,
} from "../ui";
import { useSession, type SessionContext } from "../useSession";
import { FleetNav, MissionBadge } from "./FleetNav";

type Run = (action: () => Promise<Detail>) => Promise<boolean>;

/** Fiche mission : planification (RG-42, RG-44), départ, retour (RG-43), clôture. */
export function MissionDetail({ id }: { id: number }) {
  const t = useTranslations("Fleet");
  const format = useFormatter();
  const ctx = useSession();
  const [detail, setDetail] = useState<Detail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    fleetApi.mission(ctx, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, id, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;

  const run: Run = async (action) => {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      const updated = await action();
      setDetail(updated);
      setNotice(t("detail.saved", { number: updated.number, status: t(`missionStatus.${updated.status}`) }));
      return true;
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
      return false;
    } finally {
      setPending(false);
    }
  };

  if (detail === null) {
    return (
      <>
        <FleetNav user={session.user} current={null} />
        {error ? <Alerts error={error} /> : <p className="text-muted">{t("loading")}</p>}
      </>
    );
  }
  const d = detail;
  const when = (v: string | null) => (v ? format.dateTime(new Date(v), "withTime") : "—");

  return (
    <>
      <FleetNav user={session.user} current={null} />
      <p>
        <TextLink href="/fleet">← {t("detail.back")}</TextLink>
      </p>
      <PageTitle>
        {d.number} <MissionBadge status={d.status} />
      </PageTitle>
      <Card as="div">
        <Facts>
          <Fact label={t("detail.destination")}>{d.destination}</Fact>
          <Fact label={t("detail.purpose")}>{d.purpose}</Fact>
          <Fact label={t("detail.site")}>{d.origin_site.code} – {d.origin_site.name}</Fact>
          <Fact label={t("detail.period")}>{format.dateTimeRange(new Date(d.planned_start), new Date(d.planned_end), "withTime")}</Fact>
          <Fact label={t("detail.requestedBy")}>{d.requested_by.full_name}</Fact>
          <Fact label={t("detail.vehicle")}>{d.vehicle ? `${d.vehicle.plate_number} · ${d.vehicle.label}` : "—"}</Fact>
          <Fact label={t("detail.driver")}>{d.driver?.full_name ?? "—"}</Fact>
          {d.odometer_start !== null && (
            <Fact label={t("detail.odometer")}>
              {t("detail.odometerRange", { start: format.number(d.odometer_start), end: d.odometer_end === null ? "…" : format.number(d.odometer_end) })}
            </Fact>
          )}
          {d.distance_km !== null && <Fact label={t("detail.distance")}>{t("detail.km", { km: format.number(d.distance_km) })}</Fact>}
          {d.departed_at && <Fact label={t("detail.departed")}>{when(d.departed_at)}</Fact>}
          {d.returned_at && <Fact label={t("detail.returned")}>{when(d.returned_at)}</Fact>}
          {d.status_reason && <Fact label={t("detail.reason")}>{d.status_reason}</Fact>}
          {d.odometer_note && <Fact label={t("detail.odometerNote")}>{d.odometer_note}</Fact>}
        </Facts>
      </Card>
      <Alerts notice={notice} error={error} />
      <Actions detail={d} ctx={session} run={run} pending={pending} />
      {(d.status === "EN_COURS" || d.fuel_records.length > 0) && (
        <>
          <SectionTitle>{t("detail.fuel")}</SectionTitle>
          {d.fuel_records.length === 0 ? (
            <p className="text-muted">{t("detail.noFuel")}</p>
          ) : (
            <List>
              {d.fuel_records.map((f) => (
                <li key={f.id}>
                  {format.number(f.liters)} L · {format.number(f.odometer_km)} km · {when(f.occurred_at)}
                  {f.station && ` · ${f.station}`}
                </li>
              ))}
            </List>
          )}
        </>
      )}
    </>
  );
}

function Actions({ detail: d, ctx, run, pending }: { detail: Detail; ctx: SessionContext; run: Run; pending: boolean }) {
  const t = useTranslations("Fleet");
  const format = useFormatter();
  const [vehicle, setVehicle] = useState("");
  const [driver, setDriver] = useState("");
  const [reason, setReason] = useState("");
  const [odometer, setOdometer] = useState("");
  const [fuel, setFuel] = useState("");
  const [note, setNote] = useState("");
  const c = d.can;
  if (!c.plan && !c.reject && !c.cancel && !c.start && !c.finish && !c.close) return null;
  const fuelValue = fuel.trim() ? parseNumber(fuel) : undefined;

  return (
    <Card>
      <SectionTitle>{t("actions.title")}</SectionTitle>
      {c.plan && d.candidates && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => fleetApi.plan(ctx, d.id, { vehicle_id: Number(vehicle), driver_id: Number(driver) }));
          }}
        >
          <SubTitle className="col-span-full">{t("actions.plan")}</SubTitle>
          <Field>
            {t("actions.vehicle")}
            <Select required value={vehicle} onChange={(e) => setVehicle(e.target.value)}>
              <option value="">{t("actions.choose")}</option>
              {d.candidates.vehicles.map((v) => (
                <option key={v.id} value={v.id} disabled={v.unavailable !== null}>
                  {v.plate_number} · {v.label}
                  {v.unavailable && ` (${t(`unavailable.${v.unavailable}`)})`}
                </option>
              ))}
            </Select>
          </Field>
          <Field>
            {t("actions.driver")}
            <Select required value={driver} onChange={(e) => setDriver(e.target.value)}>
              <option value="">{t("actions.choose")}</option>
              {d.candidates.drivers.map((x) => (
                <option key={x.id} value={x.id} disabled={x.unavailable !== null}>
                  {x.full_name}
                  {x.unavailable && ` (${t(`unavailable.${x.unavailable}`)})`}
                </option>
              ))}
            </Select>
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending || !vehicle || !driver}>
              {t("actions.confirmPlan")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
      {c.start && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => fleetApi.start(ctx, d.id, { odometer_start: Number(odometer), fuel_start_l: fuelValue, odometer_note: note.trim() || undefined }));
          }}
        >
          <SubTitle className="col-span-full">{t("actions.start")}</SubTitle>
          {d.vehicle_odometer_km !== null && <p className="col-span-full text-muted">{t("actions.lastReading", { km: format.number(d.vehicle_odometer_km) })}</p>}
          <Field>
            {t("actions.odometerStart")}
            <Input type="number" min={0} required value={odometer} onChange={(e) => setOdometer(e.target.value)} />
          </Field>
          <Field>
            {t("actions.fuelLevel")}
            <Input value={fuel} onChange={(e) => setFuel(e.target.value)} />
          </Field>
          {d.vehicle_odometer_km !== null && odometer !== "" && Number(odometer) < d.vehicle_odometer_km && (
            <Field className="col-span-full">
              {t("actions.odometerNote")}
              <Input required minLength={3} value={note} onChange={(e) => setNote(e.target.value)} />
            </Field>
          )}
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending || odometer === ""}>
              {t("actions.confirmStart")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
      {c.finish && (
        <FormGrid
          onSubmit={(e) => {
            e.preventDefault();
            void run(() => fleetApi.finish(ctx, d.id, { odometer_end: Number(odometer), fuel_end_l: fuelValue }));
          }}
        >
          <SubTitle className="col-span-full">{t("actions.finish")}</SubTitle>
          <Field>
            {t("actions.odometerEnd")}
            <Input type="number" min={d.odometer_start ?? 0} required value={odometer} onChange={(e) => setOdometer(e.target.value)} />
          </Field>
          <Field>
            {t("actions.fuelLevel")}
            <Input value={fuel} onChange={(e) => setFuel(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            <Button type="submit" disabled={pending || odometer === ""}>
              {t("actions.confirmFinish")}
            </Button>
          </ButtonGroup>
        </FormGrid>
      )}
      {c.close && (
        <ButtonGroup>
          <Button type="button" disabled={pending} onClick={() => run(() => fleetApi.close(ctx, d.id))}>
            {t("actions.close")}
          </Button>
        </ButtonGroup>
      )}
      {(c.reject || c.cancel) && (
        <FormGrid as="div">
          <Field className="col-span-full">
            {t("actions.reason")}
            <Input value={reason} onChange={(e) => setReason(e.target.value)} />
          </Field>
          <ButtonGroup className="col-span-full">
            {c.reject && (
              <Button type="button" variant="secondary" disabled={pending || reason.trim().length < 3} onClick={() => run(() => fleetApi.reject(ctx, d.id, reason.trim()))}>
                {t("actions.reject")}
              </Button>
            )}
            {c.cancel && (
              <Button type="button" variant="secondary" disabled={pending || reason.trim().length < 3} onClick={() => run(() => fleetApi.cancel(ctx, d.id, reason.trim()))}>
                {t("actions.cancel")}
              </Button>
            )}
          </ButtonGroup>
        </FormGrid>
      )}
    </Card>
  );
}
