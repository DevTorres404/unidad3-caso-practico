import { describe, expect, it } from "vitest";
import {
  clearSession,
  readSession,
  SESSION_STORAGE_KEY,
  writeSession,
} from "./session";
import { session } from "@/test/fixtures";
import type { Session } from "./models";

describe("Unified session storage (butaca.session.v3)", () => {
  it("stores USER, ADMIN, and SUPER_ADMIN sessions under butaca.session.v3", () => {
    writeSession(session);
    expect(localStorage.getItem(SESSION_STORAGE_KEY)).toContain("test-token");
    expect(readSession()?.user.email).toBe("user1@luna-live.test");

    const adminSession: Session = {
      token: "admin-token",
      expiresAt: Date.now() + 3600000,
      user: {
        id: "admin-1",
        email: "admin@arena-pro.test",
        name: "Arena Admin",
        role: "ADMIN",
        tenant_id: "20000000-0000-4000-8000-000000000002",
        tenant_slug: "arena-pro",
        tenant_name: "Arena Pro",
      },
    };
    writeSession(adminSession);
    expect(readSession()?.user.role).toBe("ADMIN");
    expect(readSession()?.user.tenant_slug).toBe("arena-pro");

    const superAdminSession: Session = {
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
    writeSession(superAdminSession);
    expect(readSession()?.user.role).toBe("SUPER_ADMIN");

    clearSession();
    expect(readSession()).toBeNull();
    expect(localStorage.getItem(SESSION_STORAGE_KEY)).toBeNull();
  });

  it("rejects ADMIN without tenant metadata or USER with non-null tenant metadata", () => {
    writeSession({
      ...session,
      user: { ...session.user, role: "ADMIN", tenant_id: null, tenant_slug: null },
    });
    expect(readSession()).toBeNull();

    writeSession({
      ...session,
      user: {
        ...session.user,
        role: "USER",
        tenant_id: "10000000-0000-4000-8000-000000000001",
        tenant_slug: "luna-live",
      },
    });
    expect(readSession()).toBeNull();
  });
});
