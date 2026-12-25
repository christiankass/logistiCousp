"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/auth";
import { itApi, type ItOptions, type LicenseDetail as Detail } from "@/lib/it";
import { toDate } from "@/lib/date";
import {
  Alerts,
  Badge,
  Button,
  ButtonGroup,
  ButtonLink,
  Card,
  CardGrid,
  Fact,
  Facts,
  Field,
  FormGrid,
  List,
  PageTitle,
  SectionTitle,
  Select,
  SubTitle,
  TextLink,
} from "../ui";
import { useSession } from "../useSession";
import { ExpiryBadge, ItNav } from "./ItNav";

/** Fiche d'une licence : échéance, postes utilisés, attribution à un équipement ou à une personne. */
export function LicenseDetail({ id }: { id: number }) {
  const t = useTranslations("It");
  const format = useFormatter();
  const ctx = useSession();
  const [d, setDetail] = useState<Detail | null>(null);
  const [options, setOptions] = useState<ItOptions | null>(null);
  const [target, setTarget] = useState<"asset" | "user">("asset");
  const [chosen, setChosen] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [pending, setPending] = useState(false);
  const [showKey, setShowKey] = useState(false);

  useEffect(() => {
    if (!ctx) return;
    itApi
      .getLicense(ctx, id)
      .then(setDetail)
      .catch((e) =>
        setError(e instanceof ApiError ? e.userMessage : t("networkError")),
      );
    itApi
      .options(ctx)
      .then(setOptions)
      .catch(() => undefined);
  }, [ctx, id, t]);

  if (!ctx) return <p className="text-muted">{t("loading")}</p>;
  const session = ctx;
  if (d === null) {
    return (
      <>
        <ItNav user={session.user} current="licenses" />
        {error ? (
          <Alerts error={error} />
        ) : (
          <p className="text-muted">{t("loading")}</p>
        )}
      </>
    );
  }

  const date = (v: string | null) =>
    v ? format.dateTime(toDate(v), "short") : "—";
  async function run(action: () => Promise<Detail>, message: string) {
    setPending(true);
    setError(null);
    setNotice(null);
    try {
      setDetail(await action());
      setNotice(message);
      setChosen("");
    } catch (e) {
      setError(e instanceof ApiError ? e.userMessage : t("networkError"));
    } finally {
      setPending(false);
    }
  }
  const active = d.assignments.filter((a) => a.released_at === null);
  const taken = new Set(
    active.map((a) => (a.asset ? `asset-${a.asset.id}` : `user-${a.user?.id}`)),
  );
  const equipment = (options?.equipment ?? []).filter(
    (e) =>
      e.organization_id === d.organization.id && !taken.has(`asset-${e.id}`),
  );
  const users = (options?.users ?? []).filter(
    (u) =>
      u.organization_id === d.organization.id && !taken.has(`user-${u.id}`),
  );

  return (
    <>
      <ItNav user={session.user} current="licenses" />
      <p>
        <TextLink href="/it/licenses">← {t("licenses.back")}</TextLink>
      </p>
      <PageTitle>
        {d.name} {d.version} <ExpiryBadge expiry={d.expiry} />{" "}
        {!d.is_active && <Badge>{t("licenses.inactive")}</Badge>}
      </PageTitle>
      <p className="text-muted">
        {d.number} · {t(`licenseType.${d.license_type}`)}
      </p>

      <CardGrid>
        <Card>
          <SectionTitle>{t("licenses.facts")}</SectionTitle>
          <Facts>
            <Fact label={t("licenseForm.publisher")}>{d.publisher ?? "—"}</Fact>
            <Fact label={t("licenses.seats")}>
              {d.seats === null
                ? t("licenses.unlimited", { used: d.seats_used })
                : t("licenses.seatsUsed", {
                    used: d.seats_used,
                    seats: d.seats,
                  })}
            </Fact>
            <Fact label={t("licenseForm.validFrom")}>{date(d.valid_from)}</Fact>
            <Fact label={t("licenseForm.validTo")}>
              {d.valid_to ? date(d.valid_to) : t("expiry.none")}
            </Fact>
            <Fact label={t("licenseForm.supplier")}>
              {d.supplier?.name ?? "—"}
            </Fact>
            <Fact label={t("form.purchaseOrder")}>
              {d.purchase_order ? (
                <TextLink href={`/procurement/orders/${d.purchase_order.id}`}>
                  {d.purchase_order.number}
                </TextLink>
              ) : (
                "—"
              )}
            </Fact>
            <Fact label={t("licenseForm.cost")}>
              {d.cost === null
                ? "—"
                : format.number(d.cost, {
                    style: "currency",
                    currency: d.currency,
                  })}
            </Fact>
            <Fact label={t("licenseForm.key")}>
              {d.license_key ? (
                showKey ? (
                  <code>{d.license_key}</code>
                ) : (
                  <Button
                    type="button"
                    variant="secondary"
                    onClick={() => setShowKey(true)}
                  >
                    {t("licenses.showKey")}
                  </Button>
                )
              ) : d.has_key ? (
                <span className="text-muted">{t("licenses.keyHidden")}</span>
              ) : (
                "—"
              )}
            </Fact>
          </Facts>
          {d.notes && <p className="text-sm">{d.notes}</p>}
          {d.can.edit && (
            <ButtonGroup>
              <ButtonLink
                href={`/it/licenses/${d.id}/edit`}
                variant="secondary"
              >
                {t("detail.edit")}
              </ButtonLink>
            </ButtonGroup>
          )}
        </Card>

        <Card>
          <SectionTitle>{t("licenses.assignTitle")}</SectionTitle>
          <Alerts notice={notice} error={error} />
          {d.can.assign ? (
            <FormGrid
              onSubmit={(e) => {
                e.preventDefault();
                const body =
                  target === "asset"
                    ? { asset_id: Number(chosen) }
                    : { user_id: Number(chosen) };
                void run(
                  () => itApi.assignLicense(session, d.id, body),
                  t("licenses.assigned"),
                );
              }}
            >
              <Field>
                {t("licenses.target")}
                <Select
                  value={target}
                  onChange={(e) => {
                    setTarget(e.target.value as "asset" | "user");
                    setChosen("");
                  }}
                >
                  <option value="asset">{t("licenses.toDevice")}</option>
                  <option value="user">{t("licenses.toPerson")}</option>
                </Select>
              </Field>
              <Field>
                {target === "asset"
                  ? t("licenses.device")
                  : t("licenses.person")}
                <Select
                  required
                  value={chosen}
                  onChange={(e) => setChosen(e.target.value)}
                >
                  <option value="">{t("form.choose")}</option>
                  {target === "asset"
                    ? equipment.map((x) => (
                        <option key={x.id} value={x.id}>
                          {x.hostname ?? x.inventory_number} – {x.designation}
                        </option>
                      ))
                    : users.map((u) => (
                        <option key={u.id} value={u.id}>
                          {u.full_name}
                        </option>
                      ))}
                </Select>
              </Field>
              <ButtonGroup className="col-span-full">
                <Button type="submit" disabled={pending || !chosen}>
                  {t("licenses.assign")}
                </Button>
              </ButtonGroup>
            </FormGrid>
          ) : (
            d.can.edit && (
              <p className="text-sm text-muted">
                {d.expiry === "expired"
                  ? t("licenses.renewFirst")
                  : t("licenses.noSeat")}
              </p>
            )
          )}
          <SubTitle>{t("licenses.current", { n: active.length })}</SubTitle>
          {active.length === 0 ? (
            <p className="text-muted">{t("licenses.noAssignment")}</p>
          ) : (
            <List>
              {active.map((a) => (
                <li key={a.id} className="flex items-center justify-between gap-3">
                  <span>
                    {a.asset ? (
                      <TextLink href={`/it/equipment/${a.asset.id}`}>
                        <strong>
                          {a.asset.hostname ?? a.asset.inventory_number}
                        </strong>
                      </TextLink>
                    ) : (
                      <strong>{a.user?.full_name}</strong>
                    )}{" "}
                    <span className="text-sm text-muted">
                      {a.asset ? a.asset.designation : t("licenses.namedUser")}{" "}
                      · {t("licenses.since", { date: date(a.assigned_at) })}
                    </span>
                  </span>
                  {d.can.release && (
                    <Button
                      type="button"
                      variant="secondary" size="sm"
                      disabled={pending}
                      onClick={() =>
                        run(
                          () => itApi.releaseLicense(session, d.id, a.id),
                          t("licenses.released"),
                        )
                      }
                    >
                      {t("licenses.release")}
                    </Button>
                  )}
                </li>
              ))}
            </List>
          )}
        </Card>
      </CardGrid>
    </>
  );
}
