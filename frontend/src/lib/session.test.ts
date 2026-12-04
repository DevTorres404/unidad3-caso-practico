import { describe, expect, it } from "vitest";
import {
  platformSessionStorageKey,
  readPlatformSession,
  readSession,
  savePlatformSession,
  saveSession,
  tenantSessionStorageKey,
} from "./session";
import { session } from "@/test/fixtures";
import type { Session } from "./models";

describe("Multitenant session storage", () => {
  it("isolates tenant sessions under butaca.session.v2.<slug>", () => {
    const arenaSession: Session = {
      token: "arena-token",
      expiresAt: Date.now() + 3600000,
      user: {
        ...session.user,
        id: "arena-user-1",
        email: "user1@arena-pro.test",
        tenant_id: "20000000-0000-4000-8000-000000000002",
        tenant_slug: "arena-pro",
      },
    };

    saveSession(session, "luna-live");
    saveSession(arenaSession, "arena-pro");

    expect(localStorage.getItem(tenantSessionStorageKey("luna-live"))).toContain(
      "test-token",
    );
    expect(localStorage.getItem(tenantSessionStorageKey("arena-pro"))).toContain(
      "arena-token",
    );
    expect(readSession("luna-live")?.user.email).toBe("user1@luna-live.test");
    expect(readSession("arena-pro")?.user.email).toBe("user1@arena-pro.test");

    saveSession(null, "luna-live");
    expect(readSession("luna-live")).toBeNull();
    expect(readSession("arena-pro")?.token).toBe("arena-token");
  });

  it("rejects mismatched tenant_slug or SUPER_ADMIN inside tenant storage", () => {
    saveSession(
      {
        ...session,
        user: { ...session.user, tenant_slug: "arena-pro" },
      },
      "luna-live",
    );
    expect(readSession("luna-live")).toBeNull();

    saveSession(
      {
        ...session,
        user: { ...session.user, role: "SUPER_ADMIN", tenant_slug: "luna-live" },
      },
      "luna-live",
    );
    expect(readSession("luna-live")).toBeNull();
  });

  it("isolates SUPER_ADMIN session under butaca.platform.session.v2", () => {
    const platformSession: Session = {
      token: "sa-token",
      expiresAt: Date.now() + 3600000,
      user: {
        id: "sa-1",
        email: "superadmin@platform.local",
        name: "Super Admin",
        role: "SUPER_ADMIN",
        tenant_id: null,
        tenant_slug: null,
      },
    };

    saveSession(session, "luna-live");
    savePlatformSession(platformSession);

    expect(localStorage.getItem(platformSessionStorageKey())).toContain(
      "sa-token",
    );
    expect(readPlatformSession()?.user.role).toBe("SUPER_ADMIN");
    expect(readSession("luna-live")?.token).toBe("test-token");

    savePlatformSession(null);
    expect(readPlatformSession()).toBeNull();
    expect(readSession("luna-live")?.token).toBe("test-token");
  });
});
