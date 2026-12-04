import { render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { BookingHistory } from "./history";
import { saveSession } from "@/lib/session";
import { booking, session } from "@/test/fixtures";

describe("Consolidated cross-tenant booking history", () => {
  it("renders bookings across multiple organizers with organizer badges and canonical links", async () => {
    saveSession(session);
    const fetcher = vi.fn().mockResolvedValue(
      Response.json({
        data: [
          {
            ...booking,
            id: "booking-luna",
            status: "CONFIRMED",
            event_title: "Rock Sinfónico en Quito",
            tenant_slug: "luna-live",
            tenant: {
              id: "10000000-0000-4000-8000-000000000001",
              slug: "luna-live",
              name: "Luna Live Entertainment",
              status: "ACTIVE",
              branding: { primary_color: "#e94f37", accent_color: "#e94f37" },
            },
          },
          {
            ...booking,
            id: "booking-arena",
            status: "PENDING",
            event_title: "Copa Continental de Fútbol",
            tenant_slug: "arena-pro",
            tenant: {
              id: "20000000-0000-4000-8000-000000000002",
              slug: "arena-pro",
              name: "Arena Pro Deportes & Shows",
              status: "SUSPENDED",
              branding: { primary_color: "#2563eb", accent_color: "#2563eb" },
            },
          },
        ],
      }),
    );
    vi.stubGlobal("fetch", fetcher);

    render(<BookingHistory />);

    await screen.findByRole("heading", { name: "Rock Sinfónico en Quito" });
    expect(
      screen.getByRole("heading", { name: "Copa Continental de Fútbol" }),
    ).toBeInTheDocument();
    expect(screen.getByText("Luna Live Entertainment")).toBeInTheDocument();
    expect(screen.getByText("Arena Pro Deportes & Shows")).toBeInTheDocument();
    expect(
      screen.getByText(/Organizador suspendido temporalmente/),
    ).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Ver entradas" })).toHaveAttribute(
      "href",
      "/reservas/booking-luna/entradas",
    );
    expect(screen.getByRole("link", { name: "Continuar" })).toHaveAttribute(
      "href",
      "/reservas/booking-arena",
    );
  });
});
