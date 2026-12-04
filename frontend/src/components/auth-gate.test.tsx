import { render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import {
  AdminRouteGuard,
  AuthGate,
  CustomerRouteGuard,
  PlatformRouteGuard,
} from "./auth-gate";
import { navigation } from "@/test/setup";
import { savePlatformSession, saveSession } from "@/lib/session";
import { session } from "@/test/fixtures";
import type { Session } from "@/lib/models";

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
    navigation.pathname = "/t/luna-live/reservas/b-1";
    render(
      <AuthGate>
        <p>Datos privados</p>
      </AuthGate>,
    );
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        "/t/luna-live/ingresar?next=%2Ft%2Fluna-live%2Freservas%2Fb-1",
      ),
    );
    expect(screen.queryByText("Datos privados")).not.toBeInTheDocument();
  });

  it("denies USER access to administration and redirects to tenant catalog", async () => {
    saveSession(session);
    render(
      <AuthGate admin>
        <p>Administrar eventos</p>
      </AuthGate>,
    );
    expect(screen.getByText("Acceso restringido")).toBeInTheDocument();
    expect(screen.queryByText("Administrar eventos")).not.toBeInTheDocument();
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        "/t/luna-live/eventos",
      ),
    );
  });

  it("admits admins and rejects expired credentials", () => {
    saveSession({ ...session, user: { ...session.user, role: "ADMIN" } });
    const view = render(
      <AuthGate admin>
        <p>Administrar eventos</p>
      </AuthGate>,
    );
    expect(screen.getByText("Administrar eventos")).toBeInTheDocument();
    view.unmount();
    saveSession({ ...session, expiresAt: Date.now() - 1 });
    render(
      <AuthGate>
        <p>Datos privados</p>
      </AuthGate>,
    );
    expect(screen.queryByText("Datos privados")).not.toBeInTheDocument();
  });

  it("redirects ADMIN out of customer purchase routes toward tenant admin", async () => {
    saveSession({ ...session, user: { ...session.user, role: "ADMIN" } });
    render(
      <CustomerRouteGuard>
        <p>Flujo de compra</p>
      </CustomerRouteGuard>,
    );
    expect(screen.queryByText("Flujo de compra")).not.toBeInTheDocument();
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        "/t/luna-live/admin",
      ),
    );
  });

  it("redirects SUPER_ADMIN out of tenant routes to /platform and protects /platform", async () => {
    savePlatformSession(platformSession);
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

    savePlatformSession(null);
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
        "/platform/ingresar?next=%2Fplatform",
      ),
    );
  });
});
