import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { AdminSalesPage } from "./sales-page";
import { EventSoldTicketsTab } from "./event-sold-tickets";
import { event, session } from "@/test/fixtures";
import { saveSession } from "@/lib/session";

describe("Admin sales and sold-tickets views", () => {
  it("renders tenant bookings in AdminSalesPage and applies status/event filters", async () => {
    saveSession({ ...session, user: { ...session.user, role: "ADMIN" } });
    const fetcher = vi.fn().mockImplementation((url: string) => {
      if (url.includes("/api/v1/events?")) {
        return Promise.resolve(
          Response.json({
            data: [event],
            meta: { current_page: 1, last_page: 1, total: 1 },
          }),
        );
      }
      if (url.includes("/api/v1/admin/bookings")) {
        return Promise.resolve(
          Response.json({
            data: [
              {
                id: "booking-101",
                tenant_id: "10000000-0000-4000-8000-000000000001",
                event_id: event.id,
                user_id: "user-1",
                buyer: { user_id: "user-1", identifier: "user-1" },
                seat_count: 2,
                seats: [],
                seats_summary: {
                  count: 2,
                  seat_ids: ["s1", "s2"],
                  labels: ["VIP A-1", "VIP A-2"],
                },
                status: "CONFIRMED",
                total_amount_cents: 30000,
                total_amount: 300,
                currency: "USD",
                expires_at: null,
                confirmed_at: "2026-12-04T12:01:00Z",
                cancelled_at: null,
                created_at: "2026-12-04T12:00:00Z",
              },
            ],
            meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 },
          }),
        );
      }
      return Promise.resolve(Response.json({ data: [] }));
    });
    vi.stubGlobal("fetch", fetcher);

    render(<AdminSalesPage />);

    await screen.findByRole("link", { name: "Concierto en Quito" });
    expect(screen.getByText(/VIP A-1, VIP A-2/)).toBeInTheDocument();
    expect(screen.getByText(/300/)).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText("Filtrar por estado"), {
      target: { value: "CONFIRMED" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Filtrar" }));

    await waitFor(() =>
      expect(
        fetcher.mock.calls.some(([url]) =>
          String(url).includes(
            "/api/v1/admin/bookings?page=1&per_page=20&status=CONFIRMED",
          ),
        ),
      ).toBe(true),
    );
  });

  it("renders EventSoldTicketsTab and filters by ticket status", async () => {
    saveSession({ ...session, user: { ...session.user, role: "ADMIN" } });
    const fetcher = vi.fn().mockImplementation(() =>
      Promise.resolve(
        Response.json({
          event_id: event.id,
          tenant_id: "10000000-0000-4000-8000-000000000001",
          data: [
            {
              id: "ticket-1",
              tenant_id: "10000000-0000-4000-8000-000000000001",
              ticket_code: "TKT-2026-LUNA0001",
              status: "ISSUED",
              issued_at: "2026-12-04T12:05:00Z",
              seat_id: "seat-1",
              section_name: "VIP",
              row_label: "A",
              seat_number: 1,
              seat: {
                seat_id: "seat-1",
                section_name: "VIP",
                row_label: "A",
                seat_number: 1,
              },
              booking_id: "booking-1",
              booking_status: "CONFIRMED",
              user_id: "user-1",
              booking: {
                id: "booking-1",
                status: "CONFIRMED",
                buyer_user_id: "user-1",
                buyer_identifier: "user-1",
              },
            },
          ],
          meta: { current_page: 1, per_page: 50, total: 1, last_page: 1 },
        }),
      ),
    );
    vi.stubGlobal("fetch", fetcher);

    render(<EventSoldTicketsTab eventId={event.id} />);

    await screen.findByText("TKT-2026-LUNA0001");
    expect(screen.getByText(/Fila A · Asiento 1/)).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText("Filtrar por estado del boleto"), {
      target: { value: "VOIDED" },
    });

    await waitFor(() =>
      expect(
        fetcher.mock.calls.some(([url]) =>
          String(url).includes(
            `/api/v1/admin/events/${event.id}/tickets?page=1&per_page=50&status=VOIDED`,
          ),
        ),
      ).toBe(true),
    );
  });
});
