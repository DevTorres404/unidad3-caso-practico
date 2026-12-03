import { render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { AuthGate } from "./auth-gate";
import { navigation } from "@/test/setup";
import { saveSession } from "@/lib/session";
import { session } from "@/test/fixtures";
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
  it("denies USER access to administration", () => {
    saveSession(session);
    render(
      <AuthGate admin>
        <p>Administrar eventos</p>
      </AuthGate>,
    );
    expect(screen.getByText("Acceso restringido")).toBeInTheDocument();
    expect(screen.queryByText("Administrar eventos")).not.toBeInTheDocument();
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
});
