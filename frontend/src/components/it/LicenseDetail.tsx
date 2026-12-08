"use client";

import { useFormatter, useTranslations } from "next-intl";
import { useEffect, useState } from "react";
import { Link } from "@/i18n/navigation";
import { ApiError } from "@/lib/auth";
import { itApi, type ItOptions, type LicenseDetail as Detail } from "@/lib/it";
import { Alerts, Badge, Fact, toDate } from "../common/ui";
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

  if (!ctx) return <p className="muted">{t("loading")}</p>;
  const session = ctx;
  if (d === null) {
    return (
      <>
        <ItNav user={session.user} current="licenses" />
        {error ? (
          <Alerts error={error} />
        ) : (
          <p className="muted">{t("loading")}</p>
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
        <Link href="/it/licenses">← {t("licenses.back")}</Link>
      </p>
      <h1>
        {d.name} {d.version} <ExpiryBadge expiry={d.expiry} />{" "}
        {!d.is_active && <Badge>{t("licenses.inactive")}</Badge>}
      </h1>
      <p className="muted">
        {d.number} · {t(`licenseType.${d.license_type}`)}
      </p>

      <div className="grid">
        <section className="card">
          <h2>{t("licenses.facts")}</h2>
          <dl className="facts">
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
                <Link href={`/procurement/orders/${d.purchase_order.id}`}>
                  {d.purchase_order.number}
                </Link>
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
                  <button
                    type="button"
                    className="secondary"
                    onClick={() => setShowKey(true)}
                  >
                    {t("licenses.showKey")}
                  </button>
                )
              ) : d.has_key ? (
                <span className="muted">{t("licenses.keyHidden")}</span>
              ) : (
                "—"
              )}
            </Fact>
          </dl>
          {d.notes && <p className="small">{d.notes}</p>}
          {d.can.edit && (
            <p className="actions">
              <Link
                href={`/it/licenses/${d.id}/edit`}
                className="button-link secondary"
              >
                {t("detail.edit")}
              </Link>
            </p>
          )}
        </section>

        <section className="card">
          <h2>{t("licenses.assignTitle")}</h2>
          <Alerts notice={notice} error={error} />
          {d.can.assign ? (
            <form
              className="form-grid"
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
              <label>
                {t("licenses.target")}
                <select
                  value={target}
                  onChange={(e) => {
                    setTarget(e.target.value as "asset" | "user");
                    setChosen("");
                  }}
                >
                  <option value="asset">{t("licenses.toDevice")}</option>
                  <option value="user">{t("licenses.toPerson")}</option>
                </select>
              </label>
              <label>
                {target === "asset"
                  ? t("licenses.device")
                  : t("licenses.person")}
                <select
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
                </select>
              </label>
              <div className="actions wide">
                <button type="submit" disabled={pending || !chosen}>
                  {t("licenses.assign")}
                </button>
              </div>
            </form>
          ) : (
            d.can.edit && (
              <p className="muted small">
                {d.expiry === "expired"
                  ? t("licenses.renewFirst")
                  : t("licenses.noSeat")}
              </p>
            )
          )}
          <h3>{t("licenses.current", { n: active.length })}</h3>
          {active.length === 0 ? (
            <p className="muted">{t("licenses.noAssignment")}</p>
          ) : (
            <ul className="history">
              {active.map((a) => (
                <li key={a.id} className="seat-row">
                  <span>
                    {a.asset ? (
                      <Link href={`/it/equipment/${a.asset.id}`}>
                        <strong>
                          {a.asset.hostname ?? a.asset.inventory_number}
                        </strong>
                      </Link>
                    ) : (
                      <strong>{a.user?.full_name}</strong>
                    )}{" "}
                    <span className="muted small">
                      {a.asset ? a.asset.designation : t("licenses.namedUser")}{" "}
                      · {t("licenses.since", { date: date(a.assigned_at) })}
                    </span>
                  </span>
                  {d.can.release && (
                    <button
                      type="button"
                      className="secondary small"
                      disabled={pending}
                      onClick={() =>
                        run(
                          () => itApi.releaseLicense(session, d.id, a.id),
                          t("licenses.released"),
                        )
                      }
                    >
                      {t("licenses.release")}
                    </button>
                  )}
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>
    </>
  );
}
