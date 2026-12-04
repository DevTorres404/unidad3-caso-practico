import type { Booking, Seat, Session, TicketEvent } from "@/lib/models";
export const session: Session = {
  token: "test-token",
  expiresAt: Date.now() + 3600000,
  user: {
    id: "00000000-0000-4000-8000-000000000002",
    email: "user1@luna-live.test",
    role: "USER",
    name: "Usuario 1",
    tenant_id: null,
    tenant_slug: null,
  },
};
export const adminSession: Session = {
  token: "admin-token",
  expiresAt: Date.now() + 3600000,
  user: {
    id: "00000000-0000-4000-8000-000000000003",
    email: "admin@luna-live.test",
    role: "ADMIN",
    name: "Admin Luna Live",
    tenant_id: "10000000-0000-4000-8000-000000000001",
    tenant_slug: "luna-live",
    tenant_name: "Luna Live Entertainment",
  },
};
export const superAdminSession: Session = {
  token: "platform-token",
  expiresAt: Date.now() + 3600000,
  user: {
    id: "00000000-0000-4000-8000-000000000099",
    email: "superadmin@platform.local",
    role: "SUPER_ADMIN",
    name: "Platform Super Admin",
    tenant_id: null,
    tenant_slug: null,
  },
};
export const event: TicketEvent = {
  id: "00000000-0000-4000-8000-000000000010",
  organizer_id: "00000000-0000-4000-8000-000000000011",
  title: "Concierto en Quito",
  description: "Una noche de música.",
  category: "CONCERT",
  venue_name: "Teatro Nacional",
  venue_address: "Quito",
  starts_at: "2027-01-15T23:00:00Z",
  ends_at: "2027-01-16T02:00:00Z",
  status: "PUBLISHED",
  sections: [
    {
      id: "section-1",
      event_id: "00000000-0000-4000-8000-000000000010",
      name: "VIP",
      category: "VIP",
      price_cents: 15000,
      currency: "USD",
      rows_count: 1,
      seats_per_row: 3,
      capacity: 3,
    },
  ],
};
export const seats: Seat[] = Array.from({ length: 3 }, (_, index) => ({
  id: `seat-${index + 1}`,
  event_id: event.id,
  section_id: "section-1",
  section_name: "VIP",
  row_label: "A",
  seat_number: index + 1,
  price_cents: 15000,
  status: index === 2 ? "SOLD" : "AVAILABLE",
  event_cancelled: false,
}));
export const booking: Booking = {
  id: "booking-1",
  user_id: session.user.id,
  event_id: event.id,
  status: "PENDING",
  total_amount_cents: 15000,
  currency: "USD",
  expires_at: new Date(Date.now() + 600000).toISOString(),
  cancellation_reason: null,
  created_at: "2026-12-03T17:00:00Z",
  items: [
    {
      id: "item-1",
      seat_id: "seat-1",
      section_id: "section-1",
      section_name: "VIP",
      row_label: "A",
      seat_number: 1,
      unit_price_cents: 15000,
    },
  ],
};
