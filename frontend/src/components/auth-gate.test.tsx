import { render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import {
  AdminRouteGuard,
  AuthGate,
  CustomerRouteGuard,
  PlatformRouteGuard,
} from "./auth-gate";
import { navigation } from "@/test/setup";
import { clearSession, writeSession } from "@/lib/session";
import { session } from "@/test/fixtures";
import type { Session } from "@/lib/models";

const adminSession: Session = {
  token: "admin-token",
  expiresAt: Date.now() + 3600000,
  user: {
    id: "admin-1",
    email: "admin@luna-live.test",
    name: "Luna Admin",
    role: "ADMIN",
    tenant_id: "10000000-0000-4000-8000-000000000001",
    tenant_slug: "luna-live",
  },
};

const platformSession: Session = {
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
};

describe("Route authorization", () => {
  it("redirects anonymous users and never renders protected data", async () => {
    navigation.pathname = "/reservas/b-1";
    render(
      <AuthGate>
        <p>Datos privados</p>
      </AuthGate>,
    );
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        "/ingresar?next=%2Freservas%2Fb-1",
      ),
    );
    expect(screen.queryByText("Datos privados")).not.toBeInTheDocument();
  });

  it("denies USER access to administration and redirects to /", async () => {
    writeSession(session);
    render(
      <AuthGate admin>
        <p>Administrar eventos</p>
      </AuthGate>,
    );
    expect(screen.queryByText("Administrar eventos")).not.toBeInTheDocument();
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith("/"),
    );
  });

  it("admits admins and rejects expired credentials", () => {
    writeSession(adminSession);
    const view = render(
      <AuthGate admin>
        <p>Administrar eventos</p>
      </AuthGate>,
    );
    expect(screen.getByText("Administrar eventos")).toBeInTheDocument();
    view.unmount();
    writeSession({ ...session, expiresAt: Date.now() - 1 });
    render(
      <AuthGate>
        <p>Datos privados</p>
      </AuthGate>,
    );
    expect(screen.queryByText("Datos privados")).not.toBeInTheDocument();
  });

  it("redirects ADMIN out of customer purchase routes toward /admin", async () => {
    writeSession(adminSession);
    render(
      <CustomerRouteGuard>
        <p>Flujo de compra</p>
      </CustomerRouteGuard>,
    );
    expect(screen.queryByText("Flujo de compra")).not.toBeInTheDocument();
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith("/admin"),
    );
  });

  it("redirects SUPER_ADMIN out of tenant routes to /platform and protects /platform", async () => {
    writeSession(platformSession);
    const view = render(
      <AdminRouteGuard>
        <p>Panel admin</p>
      </AdminRouteGuard>,
    );
    expect(screen.queryByText("Panel admin")).not.toBeInTheDocument();
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith("/platform"),
    );
    view.unmount();

    navigation.router.replace.mockReset();
    navigation.pathname = "/platform";
    render(
      <PlatformRouteGuard>
        <p>Consola global</p>
      </PlatformRouteGuard>,
    );
    expect(screen.getByText("Consola global")).toBeInTheDocument();

    clearSession();
    render(
      <PlatformRouteGuard>
        <p>Consola global privada</p>
      </PlatformRouteGuard>,
    );
    expect(
      screen.queryByText("Consola global privada"),
    ).not.toBeInTheDocument();
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        "/ingresar?next=%2Fplatform",
      ),
    );
  });
});
