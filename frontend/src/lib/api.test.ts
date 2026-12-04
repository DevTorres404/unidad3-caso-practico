import { describe, expect, it, vi } from "vitest";
import { api, ApiError, retryDelay } from "./api";
import { clearSession, readSession, writeSession } from "./session";
import { session } from "@/test/fixtures";

describe("API boundary", () => {
  it("uses the gateway, trusted bearer, optional X-Tenant-Slug, correlation and stable idempotency", async () => {
    writeSession(session);
    const fetcher = vi
      .fn()
      .mockResolvedValue(
        Response.json({ data: { id: "booking" } }, { status: 201 }),
      );
    vi.stubGlobal("fetch", fetcher);
    await api("/bookings", {
      method: "POST",
      authenticated: true,
      idempotencyKey: "same-key",
      tenantSlug: "luna-live",
      body: { event_id: "event" },
    });
    expect(fetcher.mock.calls[0][0]).toBe("/api/v1/bookings");
    const options = fetcher.mock.calls[0][1];
    expect(options.headers.get("Authorization")).toBe("Bearer test-token");
    expect(options.headers.get("X-Tenant-Slug")).toBe("luna-live");
    expect(options.headers.get("Idempotency-Key")).toBe("same-key");
    expect(options.headers.get("X-Correlation-Id")).toMatch(/^[0-9a-f-]{36}$/);
    expect(options.body).toBe('{"event_id":"event"}');
  });

  it("omits X-Tenant-Slug by default on public, marketplace, and platform routes", async () => {
    writeSession({
      token: "platform-token",
      expiresAt: Date.now() + 3600000,
      user: {
        id: "sa-1",
        email: "superadmin@platform.local",
        name: "Super Admin",
        role: "SUPER_ADMIN",
        tenant_id: null,
        tenant_slug: null,
      },
    });
    const fetcher = vi
      .fn()
      .mockImplementation(() => Promise.resolve(Response.json({ data: [] })));
    vi.stubGlobal("fetch", fetcher);

    await api("/events");
    expect(fetcher.mock.calls[0][1].headers.has("X-Tenant-Slug")).toBe(false);

    await api("/platform/tenants", { authenticated: true });
    expect(fetcher.mock.calls[1][1].headers.has("X-Tenant-Slug")).toBe(false);
    expect(fetcher.mock.calls[1][1].headers.get("Authorization")).toBe(
      "Bearer platform-token",
    );
    expect(readSession()?.token).toBe("platform-token");
  });

  it("does not disclose the bearer to public endpoints", async () => {
    writeSession(session);
    const fetcher = vi
      .fn()
      .mockImplementation(() => Promise.resolve(Response.json({ data: [] })));
    vi.stubGlobal("fetch", fetcher);
    await api("/events");
    expect(fetcher.mock.calls[0][1].headers.has("Authorization")).toBe(false);
    expect(fetcher.mock.calls[0][1].headers.has("X-Tenant-Slug")).toBe(false);
  });

  it("clears rejected sessions on 401 and never retries mutations automatically", async () => {
    writeSession(session);
    const fetcher = vi
      .fn()
      .mockResolvedValue(Response.json({ status: 401 }, { status: 401 }));
    vi.stubGlobal("fetch", fetcher);
    await expect(
      api("/bookings", { authenticated: true, method: "POST" }),
    ).rejects.toMatchObject({ status: 401 });
    expect(readSession()).toBeNull();
    expect(fetcher).toHaveBeenCalledTimes(1);
  });

  it("formats 403 tenant-mismatch and role-forbidden-purchase cleanly", async () => {
    writeSession(session);
    const fetcher = vi
      .fn()
      .mockResolvedValueOnce(
        Response.json(
          {
            type: "https://ticketing.local/errors/tenant-mismatch",
            status: 403,
          },
          { status: 403 },
        ),
      )
      .mockResolvedValueOnce(
        Response.json(
          {
            type: "https://ticketing.local/errors/role-forbidden-purchase",
            status: 403,
          },
          { status: 403 },
        ),
      );
    vi.stubGlobal("fetch", fetcher);

    await expect(
      api("/bookings", { authenticated: true, method: "POST" }),
    ).rejects.toMatchObject({
      status: 403,
      message:
        "No tienes autorización para operar sobre los recursos de otra organización.",
    });

    await expect(
      api("/payments", { authenticated: true, method: "POST" }),
    ).rejects.toMatchObject({
      status: 403,
      message:
        "Las cuentas de administrador no pueden comprar, reservar ni pagar entradas.",
    });
    clearSession();
  });

  it("normalizes RFC7807 and preserves retry hints", async () => {
    vi.stubGlobal(
      "fetch",
      vi
        .fn()
        .mockResolvedValue(
          Response.json(
            { status: 503, errors: { seat_ids: ["No disponible"] } },
            { status: 503, headers: { "Retry-After": "3" } },
          ),
        ),
    );
    await expect(api("/events")).rejects.toMatchObject({
      status: 503,
      retryAfter: 3,
      problem: { errors: { seat_ids: ["No disponible"] } },
    });
  });

  it("handles empty 204 and invalid success bodies", async () => {
    const fetcher = vi
      .fn()
      .mockResolvedValueOnce(new Response(null, { status: 204 }))
      .mockResolvedValueOnce(new Response("html", { status: 200 }));
    vi.stubGlobal("fetch", fetcher);
    expect(await api("/events/x", { method: "DELETE" })).toBeUndefined();
    await expect(api("/events")).rejects.toMatchObject({ status: 502 });
  });

  it("fails closed for external paths and unauthenticated writes", async () => {
    const fetcher = vi.fn();
    vi.stubGlobal("fetch", fetcher);
    await expect(api("//evil.test")).rejects.toThrow();
    await expect(api("/../internal")).rejects.toThrow();
    await expect(
      api("/payments", { authenticated: true }),
    ).rejects.toBeInstanceOf(ApiError);
    expect(fetcher).not.toHaveBeenCalled();
  });

  it("turns network failures into recoverable errors without losing the intention", async () => {
    const fetcher = vi.fn().mockRejectedValue(new TypeError("Network"));
    vi.stubGlobal("fetch", fetcher);
    await expect(
      api("/payments", { method: "POST", idempotencyKey: "fixed" }),
    ).rejects.toMatchObject({ status: 0 });
    expect(fetcher).toHaveBeenCalledTimes(1);
  });

  it("parses numeric and HTTP-date Retry-After", () => {
    expect(retryDelay("2")).toBe(2);
    expect(
      retryDelay(
        "Thu, 03 Dec 2026 12:00:03 GMT",
        Date.parse("2026-12-03T12:00:00Z"),
      ),
    ).toBe(3);
    expect(retryDelay("invalid")).toBeUndefined();
  });

  it("does not erase a new login when an older request returns 401", async () => {
    writeSession(session);
    let finish!: (response: Response) => void;
    vi.stubGlobal(
      "fetch",
      vi.fn().mockReturnValue(
        new Promise((resolve) => {
          finish = resolve;
        }),
      ),
    );
    const pending = api("/bookings", { authenticated: true });
    writeSession({ ...session, token: "newer-token" });
    finish(Response.json({ status: 401 }, { status: 401 }));
    await expect(pending).rejects.toMatchObject({ status: 401 });
    expect(readSession()?.token).toBe("newer-token");
  });
});
