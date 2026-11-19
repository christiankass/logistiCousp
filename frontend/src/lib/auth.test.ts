import { beforeEach, describe, expect, it } from "vitest";
import { clearSession, loadSession, saveSession, type Session } from "./auth";

const session = (expiresAt: string): Session => ({
  token: "1|abc",
  expiresAt,
  user: { id: 1, full_name: "A", email: "a@b.c", preferred_locale: "fr", organization: null, roles: [], modules: [] },
});

beforeEach(() => window.localStorage.clear());

describe("session", () => {
  it("relit une session valide", () => {
    saveSession(session("2030-01-01T00:00:00Z"));
    expect(loadSession(new Date("2029-12-31T23:00:00Z"))?.token).toBe("1|abc");
  });

  it("oublie une session expirée (jeton de 12 h)", () => {
    saveSession(session("2027-01-01T00:00:00Z"));
    expect(loadSession(new Date("2027-01-01T00:00:01Z"))).toBeNull();
    expect(window.localStorage.getItem("sigls.session")).toBeNull();
  });

  it("supprime la session à la déconnexion", () => {
    saveSession(session("2030-01-01T00:00:00Z"));
    clearSession();
    expect(loadSession()).toBeNull();
  });
});
