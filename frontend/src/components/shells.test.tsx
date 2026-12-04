import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { AdminShell } from "@/features/admin/shell";
import { PlatformShell } from "@/features/platform/shell";
import { PublicShell } from "@/components/public-shell";
import { saveSession, readSession } from "@/lib/session";
import { adminSession, session, superAdminSession } from "@/test/fixtures";
import { navigation } from "@/test/setup";

describe("Strict role-isolated shells", () => {
  it("renders AdminShell without TenantSwitcher or customer purchase links", () => {
    navigation.pathname = "/admin/ventas";
    saveSession(adminSession);
    render(
      <AdminShell>
        <p>Contenido admin</p>
      </AdminShell>,
    );

    expect(
      screen.getAllByText("Luna Live Entertainment").length,
    ).toBeGreaterThanOrEqual(1);
    expect(screen.queryByRole("combobox")).not.toBeInTheDocument();
    expect(screen.queryByText(/Cambiar organización/i)).not.toBeInTheDocument();

    const links = screen.getAllByRole("link");
    const hrefs = links.map((link) => link.getAttribute("href"));
    expect(hrefs).toEqual(
      expect.arrayContaining(["/admin", "/admin/eventos", "/admin/ventas"]),
    );
    expect(hrefs).not.toContain("/");
    expect(hrefs).not.toContain("/eventos");
    expect(hrefs).not.toContain("/mis-reservas");
    expect(hrefs.some((href) => href?.startsWith("/platform"))).toBe(false);

    fireEvent.click(screen.getByRole("button", { name: "Cerrar sesión" }));
    expect(readSession()).toBeNull();
    expect(navigation.router.replace).toHaveBeenCalledWith("/ingresar");
  });

  it("renders PlatformShell without TenantSwitcher or customer purchase links", () => {
    navigation.pathname = "/platform";
    saveSession(superAdminSession);
    render(
      <PlatformShell>
        <p>Contenido plataforma</p>
      </PlatformShell>,
    );

    expect(screen.getByText("Plataforma Global")).toBeInTheDocument();
    expect(screen.queryByRole("combobox")).not.toBeInTheDocument();
    expect(screen.queryByText(/Cambiar organización/i)).not.toBeInTheDocument();

    const hrefs = screen
      .getAllByRole("link")
      .map((link) => link.getAttribute("href"));
    expect(hrefs).toContain("/platform");
    expect(hrefs).not.toContain("/");
    expect(hrefs).not.toContain("/eventos");
    expect(hrefs).not.toContain("/mis-reservas");
    expect(hrefs.some((href) => href?.startsWith("/admin"))).toBe(false);

    fireEvent.click(
      screen.getByRole("button", { name: "Cerrar sesión de plataforma" }),
    );
    expect(readSession()).toBeNull();
    expect(navigation.router.replace).toHaveBeenCalledWith("/ingresar");
  });

  it("redirects ADMIN and SUPER_ADMIN away from PublicShell marketplace routes", async () => {
    navigation.pathname = "/";
    saveSession(adminSession);
    const view = render(
      <PublicShell>
        <p>Catálogo</p>
      </PublicShell>,
    );
    expect(screen.queryByText("Catálogo")).not.toBeInTheDocument();
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith("/admin"),
    );
    view.unmount();

    navigation.router.replace.mockReset();
    saveSession(superAdminSession);
    const platformView = render(
      <PublicShell>
        <p>Catálogo</p>
      </PublicShell>,
    );
    expect(screen.queryByText("Catálogo")).not.toBeInTheDocument();
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith("/platform"),
    );
    platformView.unmount();

    saveSession(session);
    render(
      <PublicShell>
        <p>Catálogo visible para comprador</p>
      </PublicShell>,
    );
    expect(
      screen.getByText("Catálogo visible para comprador"),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: "Mis reservas" }),
    ).toHaveAttribute("href", "/mis-reservas");
  });
});
