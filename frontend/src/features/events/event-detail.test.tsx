import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { EventDetail } from "./event-detail";
import { navigation } from "@/test/setup";
import { event, seats, session } from "@/test/fixtures";
import { saveSession } from "@/lib/session";
describe("Selection and reservation", () => {
  beforeEach(() => {
    navigation.params = { tenantSlug: "luna-live", id: event.id };
    saveSession(session);
  });
  function transport(
    inventory: () => typeof seats,
    reservation?: () => Promise<Response>,
  ) {
    const fetcher = vi.fn().mockImplementation((url: string) => {
      if (url.endsWith("/seats"))
        return Promise.resolve(Response.json({ data: inventory() }));
      if (url.endsWith("/availability/summary"))
        return Promise.resolve(
          Response.json({
            data: {
              event_id: event.id,
              event_cancelled: false,
              totals: { total: 3, available: 2, reserved: 0, sold: 1 },
              sections: [],
            },
          }),
        );
      if (url.endsWith("/bookings"))
        return (
          reservation?.() ??
          Promise.resolve(
            Response.json({ data: { id: "booked" } }, { status: 201 }),
          )
        );
      return Promise.resolve(Response.json({ data: event }));
    });
    vi.stubGlobal("fetch", fetcher);
    return fetcher;
  }
  it("forgets a seat lost during refresh even when it becomes available again", async () => {
    let inventory = seats;
    transport(() => inventory);
    render(<EventDetail />);
    fireEvent.click(
      await screen.findByRole("button", { name: /asiento 1: disponible/ }),
    );
    expect(
      screen.getByRole("button", { name: /Reservar mis asientos/ }),
    ).toBeEnabled();
    inventory = [{ ...seats[0], status: "RESERVED" }, ...seats.slice(1)];
    fireEvent.click(screen.getByRole("button", { name: "Actualizar" }));
    await screen.findByRole("button", { name: /asiento 1: reservado/ });
    expect(
      screen.getByRole("button", { name: /Reservar mis asientos/ }),
    ).toBeDisabled();
    inventory = seats;
    fireEvent.click(screen.getByRole("button", { name: "Actualizar" }));
    await screen.findByRole("button", { name: /asiento 1: disponible/ });
    expect(
      screen.getByRole("button", { name: /Reservar mis asientos/ }),
    ).toBeDisabled();
  });
  it("submits one reservation for a double click with a stable intent", async () => {
    let finish!: (value: Response) => void;
    const fetcher = transport(
      () => seats,
      () =>
        new Promise((resolve) => {
          finish = resolve;
        }),
    );
    render(<EventDetail />);
    fireEvent.click(
      await screen.findByRole("button", { name: /asiento 1: disponible/ }),
    );
    const button = screen.getByRole("button", {
      name: /Reservar mis asientos/,
    });
    fireEvent.click(button);
    fireEvent.click(button);
    expect(
      fetcher.mock.calls.filter(([url]) => String(url).endsWith("/bookings")),
    ).toHaveLength(1);
    finish(Response.json({ data: { id: "booked" } }, { status: 201 }));
    await waitFor(() =>
      expect(navigation.router.push).toHaveBeenCalledWith(
        "/t/luna-live/reservas/booked",
      ),
    );
    const options = fetcher.mock.calls.find(([url]) =>
      String(url).endsWith("/bookings"),
    )?.[1];
    expect(options.headers.get("Idempotency-Key")).toBeTruthy();
    expect(JSON.parse(options.body)).toEqual({
      event_id: event.id,
      seat_ids: ["seat-1"],
    });
  });
  it("refreshes availability after a conflicting reservation", async () => {
    let inventory = seats;
    transport(
      () => inventory,
      async () => {
        inventory = [{ ...seats[0], status: "RESERVED" }, ...seats.slice(1)];
        return Response.json({ status: 409 }, { status: 409 });
      },
    );
    render(<EventDetail />);
    fireEvent.click(
      await screen.findByRole("button", { name: /asiento 1: disponible/ }),
    );
    fireEvent.click(
      screen.getByRole("button", { name: /Reservar mis asientos/ }),
    );
    await screen.findByRole("alert");
    await screen.findByRole("button", { name: /asiento 1: reservado/ });
    expect(navigation.router.push).not.toHaveBeenCalled();
  });
});
