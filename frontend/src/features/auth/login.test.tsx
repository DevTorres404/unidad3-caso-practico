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

  it("uses the standalone login layout and keeps the registration return path", () => {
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
    expect(
      screen.getByRole("link", { name: "Saltar al contenido" }),
    ).toHaveAttribute("href", "#contenido");
    expect(document.getElementById("contenido")).toBeInTheDocument();
  });

  it("stores an expiring session and returns to the requested internal route", async () => {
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
      target: { value: "user1@ticketing.test" },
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
      target: { value: "user2@ticketing.test" },
    });
    fireEvent.change(screen.getByLabelText("Contraseña"), {
      target: { value: "password" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Iniciar sesión" }));
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith("/mis-reservas"),
    );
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
      target: { value: "user1@ticketing.test" },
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
