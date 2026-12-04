import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { Register } from "./register";
import { navigation } from "@/test/setup";
import { readSession } from "@/lib/session";

describe("Register", () => {
  it("registers a new account, stores an expiring session, and redirects", async () => {
    navigation.search = "next=%2Ft%2Fluna-live%2Freservas%2Fb-2";
    const fetcher = vi.fn().mockResolvedValue(
      Response.json(
        {
          token: "registered-token",
          token_type: "Bearer",
          expires_in: 3600,
          user: {
            id: "u-new",
            name: "María Gómez",
            email: "maria@ticketing.test",
            role: "USER",
            tenant_id: "10000000-0000-4000-8000-000000000001",
            tenant_slug: "luna-live",
          },
        },
        { status: 201 },
      ),
    );
    vi.stubGlobal("fetch", fetcher);
    render(<Register />);
    fireEvent.change(screen.getByLabelText("Nombre completo"), {
      target: { value: "María Gómez" },
    });
    fireEvent.change(screen.getByLabelText("Correo electrónico"), {
      target: { value: "maria@ticketing.test" },
    });
    fireEvent.change(screen.getByLabelText("Contraseña"), {
      target: { value: "secreto123" },
    });
    fireEvent.change(screen.getByLabelText("Confirmar contraseña"), {
      target: { value: "secreto123" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Crear cuenta" }));
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        "/t/luna-live/reservas/b-2",
      ),
    );
    expect(readSession()?.token).toBe("registered-token");
    expect(readSession()?.user.email).toBe("maria@ticketing.test");
    expect(readSession()!.expiresAt).toBeGreaterThan(Date.now() + 3500000);
  });

  it("blocks submission when passwords do not match", async () => {
    const fetcher = vi.fn();
    vi.stubGlobal("fetch", fetcher);
    render(<Register />);
    fireEvent.change(screen.getByLabelText("Nombre completo"), {
      target: { value: "María Gómez" },
    });
    fireEvent.change(screen.getByLabelText("Correo electrónico"), {
      target: { value: "maria@ticketing.test" },
    });
    fireEvent.change(screen.getByLabelText("Contraseña"), {
      target: { value: "secreto123" },
    });
    fireEvent.change(screen.getByLabelText("Confirmar contraseña"), {
      target: { value: "otra-clave" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Crear cuenta" }));
    const alert = await screen.findByRole("alert");
    expect(alert.textContent).toContain("Las contraseñas no coinciden.");
    expect(fetcher).not.toHaveBeenCalled();
    expect(readSession()).toBeNull();
  });

  it("shows a duplicate email error on 409 conflict without creating a session", async () => {
    vi.stubGlobal(
      "fetch",
      vi
        .fn()
        .mockResolvedValue(Response.json({ status: 409 }, { status: 409 })),
    );
    render(<Register />);
    fireEvent.change(screen.getByLabelText("Nombre completo"), {
      target: { value: "María Gómez" },
    });
    fireEvent.change(screen.getByLabelText("Correo electrónico"), {
      target: { value: "user1@luna-live.test" },
    });
    fireEvent.change(screen.getByLabelText("Contraseña"), {
      target: { value: "secreto123" },
    });
    fireEvent.change(screen.getByLabelText("Confirmar contraseña"), {
      target: { value: "secreto123" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Crear cuenta" }));
    const alert = await screen.findByRole("alert");
    expect(alert.textContent).toContain(
      "Ya existe una cuenta registrada con ese correo.",
    );
    expect(readSession()).toBeNull();
    expect(navigation.router.replace).not.toHaveBeenCalled();
  });
});
