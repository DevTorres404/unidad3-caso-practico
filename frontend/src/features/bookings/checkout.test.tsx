import { render, screen, fireEvent, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { Checkout } from "./checkout";
import { navigation } from "@/test/setup";
import { booking, event, session } from "@/test/fixtures";
import { saveSession } from "@/lib/session";
describe("Checkout lifecycle", () => {
  beforeEach(() => {
    navigation.params = { tenantSlug: "luna-live", id: booking.id };
    saveSession(session);
  });
  it("redirects an expired reservation without offering another payment", async () => {
    vi.stubGlobal(
      "fetch",
      vi
        .fn()
        .mockImplementation((url: string) =>
          Promise.resolve(
            Response.json({
              data: url.includes("/events/")
                ? event
                : { ...booking, expires_at: "2020-01-01T00:00:00Z" },
            }),
          ),
        ),
    );
    render(<Checkout />);
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        `/t/luna-live/eventos/${event.id}?reserva=expirada`,
      ),
    );
    expect(screen.queryByRole("button", { name: /^Pagar/ })).toBeDisabled();
  });
  it("requires explicit cancellation confirmation and updates the server state", async () => {
    let cancelled = false;
    const fetcher = vi.fn().mockImplementation((url: string) => {
      if (url.endsWith("/cancel")) {
        cancelled = true;
        return Promise.resolve(
          Response.json({ data: { ...booking, status: "CANCELLED" } }),
        );
      }
      return Promise.resolve(
        Response.json({
          data: url.includes("/events/")
            ? event
            : {
                ...booking,
                status: cancelled ? "CANCELLED" : "PENDING",
                expires_at: new Date(Date.now() + 600000).toISOString(),
              },
        }),
      );
    });
    vi.stubGlobal("fetch", fetcher);
    render(<Checkout />);
    fireEvent.click(
      await screen.findByRole("button", { name: "Cancelar reserva" }),
    );
    expect(
      fetcher.mock.calls.some(([url]) => String(url).endsWith("/cancel")),
    ).toBe(false);
    fireEvent.click(screen.getByRole("button", { name: "Sí, cancelar" }));
    await screen.findByRole("heading", { name: "Esta reserva fue cancelada" });
    expect(
      screen.queryByRole("button", { name: /^Pagar/ }),
    ).not.toBeInTheDocument();
  });
});
