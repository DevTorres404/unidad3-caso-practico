import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { Login } from "./login";
import { navigation } from "@/test/setup";
import { session } from "@/test/fixtures";
import { readSession } from "@/lib/session";
import { PublicShell } from "@/components/public-shell";
import { setActiveTenantSlug } from "@/lib/tenant";

describe("Login", () => {
  it("shows and hides the password without submitting or clearing credentials", () => {
    const fetcher = vi.fn();
    vi.stubGlobal("fetch", fetcher);
    render(<Login />);
    const password = screen.getByLabelText("Contraseña");
    fireEvent.change(password, { target: { value: "my-password" } });
    fireEvent.click(screen.getByRole("button", { name: "Mostrar contraseña" }));
    expect(password).toHaveAttribute("type", "text");
    expect(password).toHaveValue("my-password");
    fireEvent.click(screen.getByRole("button", { name: "Ocultar contraseña" }));
    expect(password).toHaveAttribute("type", "password");
    expect(password).toHaveValue("my-password");
    expect(fetcher).not.toHaveBeenCalled();
  });

  it("uses the standalone login layout, keeps the registration return path, and shows active tenant demo accounts", () => {
    navigation.pathname = "/t/luna-live/ingresar";
    navigation.search = "next=%2Ft%2Fluna-live%2Freservas%2Fb-1";
    render(
      <PublicShell>
        <Login />
      </PublicShell>,
    );
    expect(screen.queryByRole("navigation")).not.toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: "Explorar eventos" }),
    ).toHaveAttribute("href", "/t/luna-live");
    expect(screen.getByRole("link", { name: /Crear cuenta/ })).toHaveAttribute(
      "href",
      "/t/luna-live/registro?next=%2Ft%2Fluna-live%2Freservas%2Fb-1",
    );
    expect(
      screen.getByRole("link", { name: "Saltar al contenido" }),
    ).toHaveAttribute("href", "#contenido");
    expect(document.getElementById("contenido")).toBeInTheDocument();
    expect(screen.getByText("user1@luna-live.test")).toBeInTheDocument();
    expect(screen.getByText("admin@luna-live.test")).toBeInTheDocument();
    expect(screen.queryByText("user1@arena-pro.test")).not.toBeInTheDocument();
  });

  it("stores an expiring session and returns to the requested internal route", async () => {
    navigation.search = "next=%2Ft%2Fluna-live%2Freservas%2Fb-1";
    const fetcher = vi.fn().mockResolvedValue(
      Response.json({
        token: "new-token",
        user: session.user,
        expires_in: 3600,
      }),
    );
    vi.stubGlobal("fetch", fetcher);
    render(<Login />);
    fireEvent.change(screen.getByLabelText("Correo electrónico"), {
      target: { value: "user1@luna-live.test" },
    });
    fireEvent.change(screen.getByLabelText("Contraseña"), {
      target: { value: "password" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Iniciar sesión" }));
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        "/t/luna-live/reservas/b-1",
      ),
    );
    expect(readSession()?.token).toBe("new-token");
    expect(readSession()!.expiresAt).toBeGreaterThan(Date.now() + 3500000);
  });

  it("does not follow an external return URL and submits entered credentials", async () => {
    navigation.search = "next=https%3A%2F%2Fevil.test";
    const fetcher = vi.fn().mockResolvedValue(
      Response.json({
        token: "new-token",
        user: session.user,
        expires_in: 3600,
      }),
    );
    vi.stubGlobal("fetch", fetcher);
    render(<Login />);
    fireEvent.change(screen.getByLabelText("Correo electrónico"), {
      target: { value: "user2@luna-live.test" },
    });
    fireEvent.change(screen.getByLabelText("Contraseña"), {
      target: { value: "password" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Iniciar sesión" }));
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        "/t/luna-live/eventos",
      ),
    );
  });

  it("redirects ADMIN login straight to /t/[tenantSlug]/admin and updates demo credentials on arena-pro", async () => {
    setActiveTenantSlug("arena-pro");
    navigation.params = { tenantSlug: "arena-pro" };
    navigation.pathname = "/t/arena-pro/ingresar";
    navigation.search = "next=%2Ft%2Farena-pro%2Freservas%2Fb-1";
    const fetcher = vi.fn().mockResolvedValue(
      Response.json({
        token: "arena-admin-token",
        user: {
          ...session.user,
          email: "admin@arena-pro.test",
          role: "ADMIN",
          tenant_id: "20000000-0000-4000-8000-000000000002",
          tenant_slug: "arena-pro",
        },
        expires_in: 3600,
      }),
    );
    vi.stubGlobal("fetch", fetcher);
    render(<Login />);
    expect(screen.getByText("admin@arena-pro.test")).toBeInTheDocument();
    fireEvent.click(
      screen.getByRole("button", { name: /admin@arena-pro\.test/ }),
    );
    fireEvent.click(screen.getByRole("button", { name: "Iniciar sesión" }));
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        "/t/arena-pro/admin",
      ),
    );
    expect(readSession("arena-pro")?.token).toBe("arena-admin-token");
  });

  it("keeps failed credentials visible without creating a session", async () => {
    vi.stubGlobal(
      "fetch",
      vi
        .fn()
        .mockResolvedValue(Response.json({ status: 401 }, { status: 401 })),
    );
    render(<Login />);
    fireEvent.change(screen.getByLabelText("Correo electrónico"), {
      target: { value: "user1@luna-live.test" },
    });
    fireEvent.change(screen.getByLabelText("Contraseña"), {
      target: { value: "wrong" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Iniciar sesión" }));
    await screen.findByRole("alert");
    expect(readSession()).toBeNull();
    expect(navigation.router.replace).not.toHaveBeenCalled();
  });
});
