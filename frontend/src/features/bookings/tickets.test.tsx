import { render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { Tickets } from "./tickets";
import { navigation } from "@/test/setup";
import { booking, event, session } from "@/test/fixtures";
import { saveSession } from "@/lib/session";
describe("Digital tickets", () => {
  it("renders QR as an image and offers download without injecting SVG markup", async () => {
    navigation.params = { tenantSlug: "luna-live", id: booking.id };
    saveSession(session);
    const qr = "data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=";
    vi.stubGlobal(
      "fetch",
      vi
        .fn()
        .mockImplementation((url: string) =>
          Promise.resolve(
            Response.json(
              url.endsWith("/tickets")
                ? {
                    booking_id: booking.id,
                    tickets: [
                      {
                        id: "t-1",
                        ticket_code: "TKT-2026-AB12CD34",
                        section_name: "VIP",
                        row_label: "A",
                        seat_number: 1,
                        status: "ISSUED",
                        qr_svg_data_uri: qr,
                        qr_payload: "signed",
                      },
                    ],
                  }
                : {
                    data: url.includes("/events/")
                      ? event
                      : { ...booking, status: "CONFIRMED" },
                  },
            ),
          ),
        ),
    );
    render(<Tickets />);
    expect(
      await screen.findByRole("img", { name: /Código QR de la entrada/ }),
    ).toHaveAttribute("src", qr);
    expect(
      screen.getByRole("link", { name: "Guardar código QR" }),
    ).toHaveAttribute("download", "TKT-2026-AB12CD34.svg");
  });
  it("never requests QR tickets for a cancelled reservation", async () => {
    navigation.params = { tenantSlug: "luna-live", id: booking.id };
    saveSession(session);
    const fetcher = vi
      .fn()
      .mockImplementation((url: string) =>
        Promise.resolve(
          Response.json({
            data: url.includes("/events/")
              ? event
              : { ...booking, status: "CANCELLED" },
          }),
        ),
      );
    vi.stubGlobal("fetch", fetcher);
    render(<Tickets />);
    await screen.findByText(
      "Esta reserva todavía no tiene entradas disponibles",
    );
    expect(
      fetcher.mock.calls.some(([url]) => String(url).endsWith("/tickets")),
    ).toBe(false);
    expect(screen.queryByRole("img")).not.toBeInTheDocument();
  });
});
