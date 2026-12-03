import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { Login } from "./login";
import { navigation } from "@/test/setup";
import { session } from "@/test/fixtures";
import { readSession } from "@/lib/session";
describe("Login", () => {
  it("stores an expiring session and returns to the requested internal route", async () => {
    navigation.search = "next=%2Freservas%2Fb-1";
    const fetcher = vi
      .fn()
      .mockResolvedValue(
        Response.json({
          token: "new-token",
          user: session.user,
          expires_in: 3600,
        }),
      );
    vi.stubGlobal("fetch", fetcher);
    render(<Login />);
    fireEvent.click(screen.getByRole("button", { name: "Iniciar sesión" }));
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith("/reservas/b-1"),
    );
    expect(readSession()?.token).toBe("new-token");
    expect(readSession()!.expiresAt).toBeGreaterThan(Date.now() + 3500000);
  });
  it("does not follow an external return URL and allows quick user selection", async () => {
    navigation.search = "next=https%3A%2F%2Fevil.test";
    const fetcher = vi
      .fn()
      .mockResolvedValue(
        Response.json({
          token: "new-token",
          user: session.user,
          expires_in: 3600,
        }),
      );
    vi.stubGlobal("fetch", fetcher);
    render(<Login />);
    fireEvent.click(screen.getByRole("button", { name: "Usuario 2" }));
    expect(screen.getByLabelText("Correo electrónico")).toHaveValue(
      "user2@ticketing.test",
    );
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
    fireEvent.click(screen.getByRole("button", { name: "Iniciar sesión" }));
    await screen.findByRole("alert");
    expect(readSession()).toBeNull();
    expect(navigation.router.replace).not.toHaveBeenCalled();
  });
});
