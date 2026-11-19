import { render, screen } from "@testing-library/react";
import { NextIntlClientProvider } from "next-intl";
import { afterEach, describe, expect, it, vi } from "vitest";
import en from "../../messages/en.json";
import fr from "../../messages/fr.json";
import { formats } from "@/i18n/formats";
import { ApiStatus } from "./ApiStatus";

function renderIn(locale: "fr" | "en") {
  return render(
    <NextIntlClientProvider locale={locale} messages={locale === "fr" ? fr : en} formats={formats} timeZone="Africa/Kinshasa">
      <ApiStatus />
    </NextIntlClientProvider>,
  );
}

afterEach(() => vi.unstubAllGlobals());

describe("ApiStatus", () => {
  it("affiche l'état du serveur en français", async () => {
    const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({ status: "ok", checks: {} }), { status: 200 }));
    vi.stubGlobal("fetch", fetchMock);
    renderIn("fr");
    expect(screen.getByText("Vérification en cours…")).toBeInTheDocument();
    expect(await screen.findByText("Le serveur répond")).toBeInTheDocument();
    expect(fetchMock.mock.calls[0][1].headers["Accept-Language"]).toBe("fr");
  });

  it("shows an unreachable server in English", async () => {
    vi.stubGlobal("fetch", vi.fn().mockRejectedValue(new TypeError("network")));
    renderIn("en");
    expect(await screen.findByText("Server unreachable")).toBeInTheDocument();
  });
});
