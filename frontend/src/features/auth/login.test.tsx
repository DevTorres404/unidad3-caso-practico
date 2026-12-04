import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { Login } from "./login";
import { navigation } from "@/test/setup";
import { session } from "@/test/fixtures";
import { readSession } from "@/lib/session";
import { PublicShell } from "@/components/public-shell";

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

  it("uses the standalone login layout, preserves safe next param on /registro, and shows role demo shortcuts", () => {
    navigation.pathname = "/ingresar";
    navigation.search = "next=%2Freservas%2Fb-1";
    render(
      <PublicShell>
        <Login />
      </PublicShell>,
    );
    expect(screen.queryByRole("navigation")).not.toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: "Explorar eventos" }),
    ).toHaveAttribute("href", "/");
    expect(screen.getByRole("link", { name: /Crear cuenta/ })).toHaveAttribute(
      "href",
      "/registro?next=%2Freservas%2Fb-1",
    );
    expect(screen.getByText("user1@luna-live.test")).toBeInTheDocument();
    expect(screen.getByText("admin@luna-live.test")).toBeInTheDocument();
    expect(screen.getByText("admin@arena-pro.test")).toBeInTheDocument();
    expect(screen.getByText("superadmin@platform.local")).toBeInTheDocument();
  });

  it("stores an expiring unified session and returns to safe customer destination", async () => {
    navigation.search = "next=%2Freservas%2Fb-1";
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
      expect(navigation.router.replace).toHaveBeenCalledWith("/reservas/b-1"),
    );
    expect(readSession()?.token).toBe("new-token");
    expect(readSession()!.expiresAt).toBeGreaterThan(Date.now() + 3500000);
  });

  it("does not follow an external return URL and defaults USER to /", async () => {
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
      target: { value: "user1@luna-live.test" },
    });
    fireEvent.change(screen.getByLabelText("Contraseña"), {
      target: { value: "password" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Iniciar sesión" }));
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith("/"),
    );
  });

  it("redirects ADMIN straight to /admin ignoring customer ?next=", async () => {
    navigation.pathname = "/ingresar";
    navigation.search = "next=%2Freservas%2Fb-1";
    const fetcher = vi.fn().mockResolvedValue(
      Response.json({
        token: "arena-admin-token",
        user: {
          id: "admin-arena",
          email: "admin@arena-pro.test",
          name: "Arena Admin",
          role: "ADMIN",
          tenant_id: "20000000-0000-4000-8000-000000000002",
          tenant_slug: "arena-pro",
        },
        expires_in: 3600,
      }),
    );
    vi.stubGlobal("fetch", fetcher);
    render(<Login />);
    fireEvent.click(
      screen.getByRole("button", { name: /admin@arena-pro\.test/ }),
    );
    fireEvent.click(screen.getByRole("button", { name: "Iniciar sesión" }));
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith("/admin"),
    );
    expect(readSession()?.token).toBe("arena-admin-token");
  });

  it("redirects SUPER_ADMIN straight to /platform ignoring ?next=", async () => {
    navigation.pathname = "/ingresar";
    navigation.search = "next=%2Fadmin%2Fventas";
    const fetcher = vi.fn().mockResolvedValue(
      Response.json({
        token: "platform-token",
        user: {
          id: "sa-1",
          email: "superadmin@platform.local",
          name: "Super Admin",
          role: "SUPER_ADMIN",
          tenant_id: null,
          tenant_slug: null,
        },
        expires_in: 3600,
      }),
    );
    vi.stubGlobal("fetch", fetcher);
    render(<Login />);
    fireEvent.click(
      screen.getByRole("button", { name: /superadmin@platform\.local/ }),
    );
    fireEvent.click(screen.getByRole("button", { name: "Iniciar sesión" }));
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith("/platform"),
    );
    expect(readSession()?.token).toBe("platform-token");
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
