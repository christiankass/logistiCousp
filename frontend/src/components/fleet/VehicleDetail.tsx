"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useCallback, useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { fleetApi, type DocumentType, type VehicleDetail as Detail } from "@/lib/fleet";
import { parseNumber } from "@/lib/procurement";
import { toDate } from "@/lib/date";
import {
  Alerts,
  Badge,
  Button,
  ButtonGroup,
  ButtonLink,
  Card,
  CardGrid,
  Checkbox,
  CheckField,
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
  Table,
  Td,
  TextLink,
  Th,
  Tr,
} from "../ui";
import { useSession } from "../useSession";
import { FleetNav, MissionBadge, VehicleBadge } from "./FleetNav";

const DOC_TYPES: DocumentType[] = ["ASSURANCE", "CONTROLE_TECHNIQUE", "VIGNETTE", "CARTE_ROSE", "AUTORISATION"];

/** Fiche véhicule : documents de bord (RG-44), carburant et consommation (RG-43), missions. */
export function VehicleDetail({ id }: { id: number }) {
  const t = useTranslations("Fleet");
  const format = useFormatter();
  const ctx = useSession();
  const [d, setDetail] = useState<Detail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [doc, setDoc] = useState({ doc_type: "ASSURANCE" as DocumentType, reference: "", valid_from: "", valid_to: "" });
  const [fuel, setFuel] = useState({ liters: "", odometer_km: "", unit_price: "", station: "", is_full_tank: true });

  const load = useCallback(() => {
    if (!ctx) return;
    fleetApi.vehicle(ctx, id).then(setDetail).catch((e) => setError(e instanceof ApiError ? e.userMessage : t("networkError")));
  }, [ctx, id, t]);
  useEffect(load, [load]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;
  if (d === null) {
    return (
      <>
        <FleetNav user={session.user} current="vehicles" />
        {error ? <Alerts error={error} /> : <p className="text-muted">{t("loading")}</p>}
      </>
    );
  }
  const date = (v: string) => format.dateTime(toDate(v), "short");
  const today = new Date().toISOString().slice(0, 10);

  async function act(action: () => Promise<unknown>, message: () => string) {
    setError(null);
    setNotice(null);
    try {
      await action();
      setNotice(message());
      load();
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    }
  }

  return (
    <>
      <FleetNav user={session.user} current="vehicles" />
      <p>
        <TextLink href="/fleet/vehicles">← {t("vehicle.back")}</TextLink>
      </p>
      <PageTitle>
        {d.plate_number} <VehicleBadge status={d.status} />
      </PageTitle>
      <p className="text-muted">
        {[d.brand, d.model].filter(Boolean).join(" ")} · {t(`vehicleType.${d.vehicle_type}`)} ·{" "}
        {d.available_for_missions ? t("vehicles.available") : t("vehicles.unavailable")}
      </p>
      {d.status !== "REFORME" && session.user.modules.some((m) => m.code === "MNT") && (
        <p>
          <ButtonLink href={`/maintenance/new?vehicle=${d.id}`} variant="secondary">
            {t("vehicle.reportBreakdown")}
          </ButtonLink>
        </p>
      )}
      <Alerts notice={notice} error={error} />
      <CardGrid>
        <Card>
          <SectionTitle>{t("vehicle.facts")}</SectionTitle>
          <Facts>
            <Fact label={t("vehicles.site")}>{d.site.code} – {d.site.name}</Fact>
            <Fact label={t("vehicles.odometer")}>{format.number(d.current_odometer_km)} km</Fact>
            <Fact label={t("vehicles.fuelType")}>{t(`fuelType.${d.fuel_type}`)}</Fact>
            {d.tank_capacity_l !== null && <Fact label={t("vehicles.tank")}>{format.number(d.tank_capacity_l)} L</Fact>}
            {d.chassis_number && <Fact label={t("vehicles.chassis")}>{d.chassis_number}</Fact>}
          </Facts>
          {d.can.edit && (d.status === "DISPONIBLE" || d.status === "IMMOBILISE") && (
            <p>
              <Button
                type="button"
                variant="secondary"
                onClick={() => act(() => fleetApi.updateVehicle(session, d.id, { status: d.status === "DISPONIBLE" ? "IMMOBILISE" : "DISPONIBLE" }), () => t("vehicle.statusSaved"))}
              >
                {d.status === "DISPONIBLE" ? t("vehicle.immobilize") : t("vehicle.release")}
              </Button>
            </p>
          )}
        </Card>
        <Card>
          <SectionTitle>{t("vehicle.documentsTitle")}</SectionTitle>
          {d.documents.length === 0 ? (
            <p className="text-muted">{t("vehicle.noDocument")}</p>
          ) : (
            <List>
              {d.documents.map((x) => (
                <li key={x.id}>
                  <strong>{t(`documentType.${x.doc_type}`)}</strong> {x.reference && `· ${x.reference}`}
                  <div className="text-sm">
                    {t("vehicle.validity", { from: date(x.valid_from), to: date(x.valid_to) })}
                    {x.valid_to < today && <Badge tone="danger">{t("vehicle.expired")}</Badge>}
                  </div>
                </li>
              ))}
            </List>
          )}
          {d.can.edit && (
            <FormGrid
              onSubmit={(e) => {
                e.preventDefault();
                void act(() => fleetApi.addDocument(session, d.id, { ...doc, reference: doc.reference || undefined }), () => t("vehicle.documentSaved"));
              }}
            >
              <SubTitle className="col-span-full">{t("vehicle.addDocument")}</SubTitle>
              <Field>
                {t("vehicle.docType")}
                <Select value={doc.doc_type} onChange={(e) => setDoc({ ...doc, doc_type: e.target.value as DocumentType })}>
                  {DOC_TYPES.map((x) => (
                    <option key={x} value={x}>
                      {t(`documentType.${x}`)}
                    </option>
                  ))}
                </Select>
              </Field>
              <Field>
                {t("vehicle.reference")}
                <Input value={doc.reference} onChange={(e) => setDoc({ ...doc, reference: e.target.value })} />
              </Field>
              <Field>
                {t("vehicle.from")}
                <Input type="date" required value={doc.valid_from} onChange={(e) => setDoc({ ...doc, valid_from: e.target.value })} />
              </Field>
              <Field>
                {t("vehicle.to")}
                <Input type="date" required value={doc.valid_to} onChange={(e) => setDoc({ ...doc, valid_to: e.target.value })} />
              </Field>
              <ButtonGroup className="col-span-full">
                <Button type="submit" variant="secondary">
                  {t("vehicle.add")}
                </Button>
              </ButtonGroup>
            </FormGrid>
          )}
        </Card>
      </CardGrid>

      <SectionTitle>{t("vehicle.fuelTitle")}</SectionTitle>
      <p className="text-muted">
        {d.average_l_per_100km === null ? t("vehicle.noAverage") : t("vehicle.average", { value: format.number(d.average_l_per_100km) })}
      </p>
      {d.can.record_fuel && (
        <FormGrid
          card
          onSubmit={(e) => {
            e.preventDefault();
            void (async () => {
              setError(null);
              setNotice(null);
              try {
                const r = await fleetApi.recordFuel(session, {
                  vehicle_id: d.id, liters: parseNumber(fuel.liters), odometer_km: Number(fuel.odometer_km),
                  unit_price: fuel.unit_price ? parseNumber(fuel.unit_price) : null, station: fuel.station || undefined, is_full_tank: fuel.is_full_tank,
                });
                setNotice(r.anomaly
                  ? t("vehicle.fuelAnomaly", { consumption: format.number(r.anomaly.consumption), average: format.number(r.anomaly.average) })
                  : t("vehicle.fuelSaved"));
                setFuel({ liters: "", odometer_km: "", unit_price: "", station: "", is_full_tank: true });
                load();
              } catch (err) {
                setError(err instanceof ApiError ? err.userMessage : t("networkError"));
              }
            })();
          }}
        >
          <SubTitle className="col-span-full">{t("vehicle.recordFuel")}</SubTitle>
          <Field>
            {t("vehicle.liters")}
            <Input required value={fuel.liters} onChange={(e) => setFuel({ ...fuel, liters: e.target.value })} />
          </Field>
          <Field>
            {t("vehicle.odometer")}
            <Input type="number" min={0} required value={fuel.odometer_km} onChange={(e) => setFuel({ ...fuel, odometer_km: e.target.value })} />
          </Field>
          <Field>
            {t("vehicle.unitPrice")}
            <Input value={fuel.unit_price} onChange={(e) => setFuel({ ...fuel, unit_price: e.target.value })} />
          </Field>
          <Field>
            {t("vehicle.station")}
            <Input value={fuel.station} onChange={(e) => setFuel({ ...fuel, station: e.target.value })} />
          </Field>
          <CheckField>
            <Checkbox checked={fuel.is_full_tank} onChange={(e) => setFuel({ ...fuel, is_full_tank: e.target.checked })} />
            {t("vehicle.fullTank")}
          </CheckField>
          <ButtonGroup className="col-span-full">
            <Button type="submit">{t("vehicle.confirmFuel")}</Button>
          </ButtonGroup>
        </FormGrid>
      )}
      {d.fuel_records.length === 0 ? (
        <p className="text-muted">{t("vehicle.noFuel")}</p>
      ) : (
        <Table>
          <thead>
            <Tr>
              <Th>{t("vehicle.odometer")}</Th>
              <Th align="right">{t("vehicle.liters")}</Th>
              <Th align="right">{t("vehicle.consumption")}</Th>
              <Th>{t("vehicle.station")}</Th>
            </Tr>
          </thead>
          <tbody>
            {d.fuel_records.map((f) => (
              <Tr key={f.id}>
                <Td>
                  {format.number(f.odometer_km)} km
                  <div className="text-xs text-muted">{format.dateTime(new Date(f.occurred_at), "short")}</div>
                </Td>
                <Td align="right">{format.number(f.liters)}</Td>
                <Td align="right">
                  {f.l_per_100km === null ? "—" : format.number(f.l_per_100km)}
                  {f.anomaly && (
                    <div>
                      <Badge tone="danger" title={t("vehicle.anomaly")}>
                        {t("vehicle.anomaly")}
                      </Badge>
                    </div>
                  )}
                </Td>
                <Td>{f.station ?? "—"}</Td>
              </Tr>
            ))}
          </tbody>
        </Table>
      )}

      <SectionTitle>{t("vehicle.missions")}</SectionTitle>
      {d.missions.length === 0 ? (
        <p className="text-muted">{t("vehicle.noMission")}</p>
      ) : (
        <List>
          {d.missions.map((m) => (
            <li key={m.id}>
              <TextLink href={`/fleet/missions/${m.id}`}>{m.number}</TextLink> <MissionBadge status={m.status} /> · {m.destination}
              {m.driver && ` · ${m.driver}`}
              {m.distance_km !== null && ` · ${format.number(m.distance_km)} km`}
            </li>
          ))}
        </List>
      )}
    </>
  );
}
