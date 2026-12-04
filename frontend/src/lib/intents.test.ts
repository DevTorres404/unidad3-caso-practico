import { describe, expect, it } from "vitest";
import {
  bookingIntent,
  bookingIntentKey,
  intentStorage,
  paymentIntentKey,
} from "./intents";

describe("Tenant-partitioned idempotency intents", () => {
  it("partitions booking and payment intent keys by tenantSlug", () => {
    expect(bookingIntentKey("luna-live", "u1", "e1")).toBe(
      "butaca.booking:luna-live:u1:e1",
    );
    expect(bookingIntentKey("arena-pro", "u1", "e1")).toBe(
      "butaca.booking:arena-pro:u1:e1",
    );
    expect(paymentIntentKey("luna-live", "b1")).toBe(
      "butaca.payment:luna-live:b1",
    );
    expect(paymentIntentKey("arena-pro", "b1")).toBe(
      "butaca.payment:arena-pro:b1",
    );

    const lunaIntent = bookingIntent("luna-live", "u1", "e1", ["s2", "s1"]);
    const arenaIntent = bookingIntent("arena-pro", "u1", "e1", ["s2", "s1"]);

    expect(lunaIntent.key).not.toBe(arenaIntent.key);
    expect(lunaIntent.payload.seat_ids).toEqual(["s1", "s2"]);

    intentStorage.removeItem(bookingIntentKey("luna-live", "u1", "e1"));
    expect(
      intentStorage.getItem(bookingIntentKey("luna-live", "u1", "e1")),
    ).toBeNull();
    expect(
      intentStorage.getItem(bookingIntentKey("arena-pro", "u1", "e1")),
    ).not.toBeNull();
  });
});
