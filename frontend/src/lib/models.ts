export type Category = "CONCERT" | "SPORTS" | "SHOW";
export type EventStatus = "DRAFT" | "PUBLISHED" | "CANCELLED" | "COMPLETED";
export type BookingStatus = "PENDING" | "CONFIRMED" | "CANCELLED" | "EXPIRED";
export interface User {
  id: string;
  email: string;
  name?: string;
  role: "USER" | "ADMIN";
}
export interface Session {
  token: string;
  user: User;
  expiresAt: number;
}
export interface Section {
  id: string;
  event_id: string;
  name: string;
  category: "VIP" | "GENERAL" | "TRIBUNA";
  price_cents: number;
  currency: string;
  rows_count: number;
  seats_per_row: number;
  capacity: number;
}
export interface TicketEvent {
  id: string;
  organizer_id: string;
  organizer?: { id: string; name: string };
  title: string;
  description: string | null;
  image_url?: string | null;
  category: Category;
  venue_name: string;
  venue_address: string;
  starts_at: string;
  ends_at: string;
  status: EventStatus;
  sections?: Section[];
  total_capacity?: number;
}
export interface Seat {
  id: string;
  event_id: string;
  section_id: string;
  section_name: string;
  row_label: string;
  seat_number: number;
  price_cents: number;
  status: "AVAILABLE" | "RESERVED" | "SOLD";
  event_cancelled: boolean;
}
export interface Availability {
  event_id: string;
  event_cancelled: boolean;
  totals: { total: number; available: number; reserved: number; sold: number };
  sections: {
    section_id: string;
    section_name: string;
    price_cents: number;
    total: number;
    available: number;
    reserved: number;
    sold: number;
  }[];
}
export interface BookingItem {
  id: string;
  seat_id: string;
  section_id: string;
  section_name: string;
  row_label: string;
  seat_number: number;
  unit_price_cents: number;
}
export interface Booking {
  id: string;
  user_id: string;
  event_id: string;
  status: BookingStatus;
  total_amount_cents: number;
  currency: string;
  expires_at: string;
  cancellation_reason: string | null;
  items: BookingItem[];
  created_at: string;
}
export type PaymentMethod =
  "SIMULATED_CARD" | "SIMULATED_WALLET" | "SIMULATED_TRANSFER";
export type SimulationMode = "AUTO" | "APPROVE" | "REJECT";
export interface Payment {
  id: string;
  booking_id: string;
  status: "PENDING" | "APPROVED" | "REJECTED";
  failure_reason: string | null;
  amount_cents: number;
  provider_reference: string;
}
export interface Ticket {
  id: string;
  ticket_code: string;
  section_name: string;
  row_label: string;
  seat_number: number;
  status: "ISSUED" | "VOIDED";
  qr_svg_data_uri: string;
  qr_payload: string;
}
export interface Envelope<T> {
  data: T;
}
export interface Page<T> extends Envelope<T[]> {
  meta: { current_page: number; last_page: number; total: number };
}
export interface Problem {
  status: number;
  title?: string;
  detail?: string;
  correlation_id?: string;
  errors?: Record<string, string[] | string>;
}
