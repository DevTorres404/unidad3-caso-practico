import { describe, expect, it } from "vitest";
import {
  reconcileSelection,
  selectionTotal,
  secondsRemaining,
  formatCountdown,
  safeReturnPath,
  intentFor,
  canonical,
  nextEventStates,
} from "./rules";
import { priceToCents, toLocalInput, toUtc } from "./admin";
import { seats } from "@/test/fixtures";
describe("Seat selection", () => {
  it("removes duplicates, sold, cancelled, missing and newly reserved seats", () => {
    expect(
      reconcileSelection(
        ["seat-1", "seat-1", "seat-2", "seat-3", "missing"],
        [seats[0], { ...seats[1], status: "RESERVED" }, seats[2]],
      ),
    ).toEqual(["seat-1"]);
    expect(
      reconcileSelection(["seat-1"], [{ ...seats[0], event_cancelled: true }]),
    ).toEqual([]);
  });
  it("limits the selection to ten seats and totals eligible integer cents", () => {
    const many = Array.from({ length: 12 }, (_, i) => ({
      ...seats[0],
      id: String(i),
    }));
    expect(
      reconcileSelection(
        many.map((seat) => seat.id),
        many,
      ),
    ).toHaveLength(10);
    expect(
      selectionTotal(["seat-1", "seat-1", "seat-2", "seat-3"], seats),
    ).toBe(30000);
  });
});
describe("Reservation time and navigation", () => {
  it("clamps expired and invalid deadlines and rounds up seconds", () => {
    expect(
      secondsRemaining(
        "2026-12-03T12:00:00Z",
        Date.parse("2026-12-03T11:59:59.100Z"),
      ),
    ).toBe(1);
    expect(secondsRemaining("invalid")).toBe(0);
    expect(secondsRemaining("2020-01-01")).toBe(0);
    expect(formatCountdown(600)).toBe("10:00");
  });
  it.each([
    "https://evil.test",
    "//evil.test",
    "/\\evil.test",
    "/ingresar?next=//evil.test",
    "/t/luna-live/admin",
    null,
  ])("rejects unsafe return path %s", (path) =>
    expect(safeReturnPath(path)).toBe("/"),
  );
  it("preserves internal return destinations and enforces role isolation", () => {
    expect(safeReturnPath("/admin/eventos")).toBe("/admin/eventos");
    expect(safeReturnPath("/mis-reservas", "USER")).toBe("/mis-reservas");
    expect(safeReturnPath("/admin/eventos", "USER")).toBe("/");
    expect(safeReturnPath("/mis-reservas", "ADMIN")).toBe("/admin");
    expect(safeReturnPath("/admin/ventas", "ADMIN")).toBe("/admin/ventas");
    expect(safeReturnPath("/admin/ventas", "SUPER_ADMIN")).toBe("/platform");
    expect(safeReturnPath("/platform/tenants/t1", "SUPER_ADMIN")).toBe(
      "/platform/tenants/t1",
    );
  });
});
describe("Idempotency", () => {
  it("keeps one key across retries, reordered payload and reload", () => {
    const first = intentFor(
      "intent",
      { event_id: "e", seat_ids: ["1"] },
      sessionStorage,
    );
    expect(
      intentFor("intent", { seat_ids: ["1"], event_id: "e" }, sessionStorage)
        .key,
    ).toBe(first.key);
    expect(
      intentFor("intent", { event_id: "e", seat_ids: ["2"] }, sessionStorage)
        .key,
    ).not.toBe(first.key);
    expect(canonical({ b: 2, a: { z: 1, c: 2 } })).toBe(
      canonical({ a: { c: 2, z: 1 }, b: 2 }),
    );
  });
  it("replaces corrupt persisted intentions", () => {
    sessionStorage.setItem("intent", "broken");
    expect(intentFor("intent", {}, sessionStorage).key).toBeTruthy();
  });
});
describe("Administration values", () => {
  it.each([
    ["0.29", 29],
    ["12,50", 1250],
    ["12", 1200],
    ["0", null],
    ["1.001", null],
    ["-10", null],
    ["NaN", null],
    ["99999999999", null],
  ])("converts %s into integer cents", (value, expected) =>
    expect(priceToCents(String(value))).toBe(expected),
  );
  it("uses Ecuador time independently of the computer timezone", () => {
    expect(toLocalInput("2027-01-15T23:00:00Z")).toBe("2027-01-15T18:00");
    expect(toUtc("2027-01-15T18:00")).toBe("2027-01-15T23:00:00.000Z");
  });
  it("never permits reopening cancelled or completed events", () => {
    expect(nextEventStates("CANCELLED")).toEqual(["CANCELLED"]);
    expect(nextEventStates("COMPLETED")).toEqual(["COMPLETED"]);
    expect(nextEventStates("PUBLISHED")).not.toContain("DRAFT");
  });
});
