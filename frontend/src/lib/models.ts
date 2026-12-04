export type Category = "CONCERT" | "SPORTS" | "SHOW";
export type EventStatus = "DRAFT" | "PUBLISHED" | "CANCELLED" | "COMPLETED";
export type BookingStatus = "PENDING" | "CONFIRMED" | "CANCELLED" | "EXPIRED";
export type TenantStatus = "ACTIVE" | "SUSPENDED";
export type UserRole = "USER" | "ADMIN" | "SUPER_ADMIN";

export interface TenantBranding {
  primary_color: string | null;
  accent_color?: string | null;
  logo_url: string | null;
  tagline: string | null;
}

export interface TenantSummary {
  id: string;
  slug: string;
  name: string;
  status?: TenantStatus;
  branding?: TenantBranding;
}

export interface Tenant {
  id: string;
  slug: string;
  name: string;
  status: TenantStatus;
  branding?: TenantBranding;
  created_at?: string;
  updated_at?: string;
}

export interface User {
  id: string;
  email: string;
  name?: string;
  role: UserRole;
  tenant_id: string | null;
  tenant_slug: string | null;
  tenant_name?: string | null;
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

export interface Organizer {
  id: string;
  tenant_id?: string;
  name: string;
  contact_email?: string | null;
}

export interface TenantAdminSummary {
  id: string;
  name: string;
  email: string;
  role: UserRole;
  tenant_id: string | null;
  tenant_slug: string | null;
  tenant_name?: string | null;
  created_at?: string | null;
}

export interface TicketEvent {
  id: string;
  tenant_id?: string;
  tenant_slug?: string | null;
  tenant_name?: string | null;
  tenant?: TenantSummary | null;
  organizer_id: string;
  organizer?: Organizer;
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
  tenant_id?: string;
  tenant_slug?: string | null;
  tenant_name?: string | null;
  tenant?: TenantSummary | null;
  user_id: string;
  event_id: string;
  event_title?: string;
  event?: {
    id: string;
    title: string;
    starts_at?: string | null;
    venue_name?: string | null;
    category?: Category | null;
  } | null;
  status: BookingStatus;
  total_amount_cents: number;
  currency: string;
  expires_at: string;
  cancellation_reason: string | null;
  items: BookingItem[];
  created_at: string;
}

export interface AdminBookingSeat {
  seat_id: string;
  section_name: string;
  row_label: string;
  seat_number: number;
  label: string;
}

export interface AdminBookingSummary {
  id: string;
  tenant_id: string;
  event_id: string;
  user_id: string;
  buyer: {
    user_id: string;
    identifier: string;
  };
  seat_count: number;
  seats: AdminBookingSeat[];
  seats_summary: {
    count: number;
    seat_ids: string[];
    labels: string[];
  };
  status: BookingStatus;
  total_amount_cents: number;
  total_amount: number;
  currency: string;
  expires_at: string | null;
  confirmed_at: string | null;
  cancelled_at: string | null;
  created_at: string;
}

export interface AdminEventTicket {
  id: string;
  tenant_id: string;
  ticket_code: string;
  status: "ISSUED" | "VOIDED";
  issued_at: string | null;
  seat_id: string;
  section_name: string;
  row_label: string;
  seat_number: number;
  seat: {
    seat_id: string;
    section_name: string;
    row_label: string;
    seat_number: number;
  };
  booking_id: string;
  booking_status: BookingStatus | null;
  user_id: string;
  booking: {
    id: string;
    status: BookingStatus | null;
    buyer_user_id: string;
    buyer_identifier: string;
  };
}

export type PaymentMethod =
  | "SIMULATED_CARD"
  | "SIMULATED_WALLET"
  | "SIMULATED_TRANSFER";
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

export interface EventMetricsCounters {
  DRAFT: number;
  PUBLISHED: number;
  COMPLETED: number;
  CANCELLED: number;
  total: number;
}

export interface SeatMetricsCounters {
  AVAILABLE: number;
  RESERVED: number;
  SOLD: number;
  total: number;
}

export interface BookingMetricsCounters {
  PENDING: number;
  CONFIRMED: number;
  CANCELLED: number;
  EXPIRED: number;
  total: number;
}

export interface TicketMetricsCounters {
  ISSUED: number;
  VOIDED: number;
  total: number;
}

export interface PaymentMetricsCounters {
  APPROVED: number;
  REJECTED: number;
  total: number;
  revenue_by_currency: Record<string, number>;
}

export interface TenantMetricsSummaryItem {
  tenant: {
    id: string;
    slug: string;
    name: string;
    status: TenantStatus;
  };
  events: EventMetricsCounters;
  seats: SeatMetricsCounters;
  bookings: BookingMetricsCounters;
  tickets: TicketMetricsCounters;
  payments: PaymentMetricsCounters;
}

export interface PlatformMetricsOverview {
  generated_at: string;
  summary: {
    tenants: {
      total: number;
      active: number;
      suspended: number;
    };
    events: EventMetricsCounters;
    seats: SeatMetricsCounters;
    bookings: BookingMetricsCounters;
    tickets: TicketMetricsCounters;
    payments: PaymentMetricsCounters;
  };
  tenants: TenantMetricsSummaryItem[];
}

export interface TenantMetricsDetail {
  generated_at: string;
  tenant: Tenant;
  events: EventMetricsCounters;
  seats: SeatMetricsCounters;
  bookings: BookingMetricsCounters;
  tickets: TicketMetricsCounters;
  payments: PaymentMetricsCounters;
}

export interface Envelope<T> {
  data: T;
}

export interface Page<T> extends Envelope<T[]> {
  meta: {
    current_page: number;
    per_page?: number;
    last_page: number;
    total: number;
  };
}

export interface AdminEventTicketsResponse extends Page<AdminEventTicket> {
  event_id: string;
  tenant_id: string;
}

export type MultitenantProblemCode =
  | "tenant-required"
  | "tenant-header-conflict"
  | "tenant-not-found"
  | "tenant-suspended"
  | "tenant-mismatch"
  | "role-forbidden-purchase"
  | "role-forbidden";

export type MultitenantProblemType =
  `https://ticketing.local/errors/${MultitenantProblemCode}`;

export interface Problem {
  type?: MultitenantProblemType | string;
  status: number;
  title?: string;
  detail?: string;
  instance?: string;
  correlation_id?: string;
  errors?: Record<string, string[] | string>;
}
