import fs from 'node:fs';

// Public contracts are aggregated by api-gateway. Internal contracts remain in their owning services.
const eventBody = {
  organizer_id: 'uuid',
  title: 'string',
  description: '?string',
  image_url: '?string',
  category: 'CONCERT|SPORTS|SHOW',
  venue_name: 'string',
  venue_address: 'string',
  starts_at: 'date-time',
  ends_at: 'date-time',
};

const eventUpdateBody = {
  title: '?string',
  description: '?string',
  image_url: '?string',
  category: '?CONCERT|SPORTS|SHOW',
  venue_name: '?string',
  venue_address: '?string',
  starts_at: '?date-time',
  ends_at: '?date-time',
  status: '?DRAFT|PUBLISHED|CANCELLED|COMPLETED',
};

const sectionBody = {
  name: 'string',
  category: 'VIP|GENERAL|TRIBUNA',
  price_cents: 'integer',
  currency: '?string',
  rows_count: 'integer',
  seats_per_row: 'integer',
};

const createTenantBody = {
  slug: 'string',
  name: 'string',
  status: '?ACTIVE|SUSPENDED',
  branding: '?object',
  admin: '?ref:CreateTenantAdminInput',
};

const updateTenantBody = {
  name: '?string',
  status: '?ACTIVE|SUSPENDED',
  branding: '?object',
};

/**
 * Tuple format:
 * [method, route, summary, body, access, query, responseSchema, tags]
 * access: 'public' | 'marketplace_public' | 'tenant_public' | 'tenant_user' | 'tenant_customer' | 'tenant_admin' | 'platform_public' | 'platform_admin' | 'internal' | 'internal_platform' | 'internal_marketplace'
 */
const serviceContracts = {
  'events-service': [
    ['get', '/events', 'List published events for active tenant (gateway aggregates marketplace when X-Tenant-Slug is omitted)', null, 'tenant_public', { q: 'string', category: 'CONCERT|SPORTS|SHOW', from: 'date-time', to: 'date-time', page: 'integer', per_page: 'integer' }, null, ['Events']],
    ['post', '/events', 'Create draft event (ADMIN, auto-resolved from ADMIN token if X-Tenant-Slug omitted)', eventBody, 'tenant_admin', {}, 'Event', ['Events']],
    ['get', '/events/{eventId}', 'Get event details with sections (gateway auto-resolves tenant by eventId)', null, 'tenant_public', {}, 'Event', ['Events']],
    ['put', '/events/{eventId}', 'Update, publish, or cancel event (ADMIN)', eventUpdateBody, 'tenant_admin', {}, 'Event', ['Events']],
    ['delete', '/events/{eventId}', 'Delete draft or cancel published event (ADMIN)', null, 'tenant_admin', {}, null, ['Events']],
    ['get', '/events/{eventId}/sections', 'List event sections (gateway auto-resolves tenant by eventId)', null, 'tenant_public', {}, null, ['Sections']],
    ['post', '/events/{eventId}/sections', 'Create event section (ADMIN)', sectionBody, 'tenant_admin', {}, null, ['Sections']],
    ['put', '/events/{eventId}/sections/{sectionId}', 'Update event section (ADMIN)', sectionBody, 'tenant_admin', {}, null, ['Sections']],
    ['delete', '/events/{eventId}/sections/{sectionId}', 'Delete event section (ADMIN)', null, 'tenant_admin', {}, null, ['Sections']],
    ['get', '/organizers', 'List organizers for active tenant (ADMIN only, auto-resolved from ADMIN token if X-Tenant-Slug omitted)', null, 'tenant_admin', {}, 'Organizer', ['Organizers']],
    ['post', '/internal/tenants/bootstrap', 'Idempotently create the default organizer for an onboarded tenant under RLS', { name: 'string', contact_email: 'email' }, 'internal', {}, 'Organizer', ['Organizers Internal']],
    ['get', '/internal/marketplace/events', 'Internal marketplace non-PII published events across active tenants (SECURITY DEFINER)', null, 'internal_marketplace', { tenant_ids: 'uuid[]', category: 'CONCERT|SPORTS|SHOW', search: 'string', page: 'integer', per_page: 'integer' }, null, ['Marketplace Internal']],
    ['get', '/internal/marketplace/events/{eventId}/tenant', 'Internal lookup of owning tenant_id for an eventId', null, 'internal_marketplace', {}, null, ['Marketplace Internal']],
    ['get', '/internal/marketplace/events/{eventId}/sections', 'Internal lookup of event sections across tenants', null, 'internal_marketplace', {}, null, ['Marketplace Internal']],
    ['get', '/internal/platform/metrics', 'Internal non-PII event metrics across tenants', null, 'internal_platform', { tenant_id: 'uuid' }, null, ['Platform Internal']],
  ],
  'availability-service': [
    ['get', '/events/{eventId}/seats', 'List seats for an event (gateway auto-resolves tenant by eventId)', null, 'tenant_public', { status: 'AVAILABLE|RESERVED|SOLD', section_id: 'uuid' }, null, ['Availability']],
    ['get', '/events/{eventId}/availability/summary', 'Get seat availability summary per section (gateway auto-resolves tenant by eventId)', null, 'tenant_public', {}, null, ['Availability']],
    ['post', '/internal/seats/reserve', 'Atomically reserve seats for a booking', { event_id: 'uuid', booking_id: 'uuid', user_id: 'uuid', seat_ids: 'uuid[]', expires_at: 'date-time' }, 'internal', {}, null, ['Availability Internal']],
    ['post', '/internal/seats/confirm', 'Confirm reserved seats as sold', { booking_id: 'uuid', seat_ids: 'uuid[]', confirmed_at: 'date-time' }, 'internal', {}, null, ['Availability Internal']],
    ['post', '/internal/seats/release', 'Release reserved or sold seats', { booking_id: 'uuid', seat_ids: 'uuid[]', reason: 'BOOKING_CANCELLED|BOOKING_EXPIRED|PAYMENT_REJECTED|COMPENSATION|EVENT_CANCELLED' }, 'internal', {}, null, ['Availability Internal']],
    ['get', '/internal/platform/metrics', 'Internal non-PII seat metrics across tenants', null, 'internal_platform', { tenant_id: 'uuid' }, null, ['Platform Internal']],
  ],
  'bookings-service': [
    ['post', '/bookings', 'Create temporary reservation (USER only, TTL 600s; gateway auto-resolves tenant by event_id)', { event_id: 'uuid', seat_ids: 'uuid[]' }, 'tenant_customer_idempotent', {}, 'Booking', ['Bookings']],
    ['get', '/bookings/{bookingId}', 'Get booking details (gateway auto-resolves tenant by bookingId)', null, 'tenant_user', {}, 'Booking', ['Bookings']],
    ['get', '/users/{userId}/bookings', 'List bookings for user (gateway consolidates cross-tenant history when X-Tenant-Slug is omitted)', null, 'tenant_user', {}, null, ['Bookings']],
    ['post', '/bookings/{bookingId}/cancel', 'Cancel PENDING booking (USER only; gateway auto-resolves tenant by bookingId)', null, 'tenant_customer', {}, 'Booking', ['Bookings']],
    ['get', '/bookings/{bookingId}/tickets', 'List digital QR tickets for CONFIRMED booking (gateway auto-resolves tenant by bookingId)', null, 'tenant_user', {}, null, ['Tickets']],
    ['get', '/tickets/{ticketCode}', 'Get digital QR ticket by code (gateway auto-resolves tenant by ticketCode)', null, 'tenant_user', {}, 'Ticket', ['Tickets']],
    ['get', '/admin/bookings', 'List tenant-scoped bookings for organizer admin (auto-resolved from ADMIN token)', null, 'tenant_admin', { page: 'integer', per_page: 'integer', event_id: 'uuid', status: 'PENDING|CONFIRMED|CANCELLED|EXPIRED', from: 'date-time', to: 'date-time' }, 'AdminBookingSummary', ['Admin Sales']],
    ['get', '/admin/events/{eventId}/tickets', 'List issued and voided tickets for a tenant event (ADMIN)', null, 'tenant_admin', { page: 'integer', per_page: 'integer', status: 'ISSUED|VOIDED' }, 'AdminEventTicket', ['Admin Sales']],
    ['get', '/internal/bookings/{bookingId}', 'Internal booking lookup for payments-service', null, 'internal', {}, 'Booking', ['Bookings Internal']],
    ['get', '/internal/marketplace/users/{userId}/bookings', 'Internal cross-tenant buyer booking history (SECURITY DEFINER)', null, 'internal_marketplace', {}, null, ['Marketplace Internal']],
    ['get', '/internal/marketplace/bookings/{bookingId}/tenant', 'Internal lookup of owning tenant_id for a bookingId', null, 'internal_marketplace', {}, null, ['Marketplace Internal']],
    ['get', '/internal/marketplace/tickets/{ticketCode}/tenant', 'Internal lookup of owning tenant_id for a ticketCode', null, 'internal_marketplace', {}, null, ['Marketplace Internal']],
    ['get', '/internal/platform/metrics', 'Internal non-PII booking and ticket metrics across tenants', null, 'internal_platform', { tenant_id: 'uuid' }, null, ['Platform Internal']],
  ],
  'payments-service': [
    ['post', '/payments', 'Register simulated payment (USER only; gateway auto-resolves tenant by booking_id)', { booking_id: 'uuid', amount_cents: 'integer', currency: 'USD', payment_method: 'SIMULATED_CARD|SIMULATED_WALLET|SIMULATED_TRANSFER', simulation_mode: '?AUTO|APPROVE|REJECT' }, 'tenant_customer_idempotent', {}, 'Payment', ['Payments']],
    ['get', '/payments/{paymentId}', 'Get payment details (gateway auto-resolves tenant by paymentId)', null, 'tenant_user', {}, 'Payment', ['Payments']],
    ['get', '/bookings/{bookingId}/payments', 'List payments for a booking (gateway auto-resolves tenant by bookingId)', null, 'tenant_user', {}, null, ['Payments']],
    ['get', '/internal/marketplace/payments/{paymentId}/tenant', 'Internal lookup of owning tenant_id for a paymentId', null, 'internal_marketplace', {}, null, ['Marketplace Internal']],
    ['get', '/internal/platform/metrics', 'Internal non-PII payment and revenue metrics across tenants', null, 'internal_platform', { tenant_id: 'uuid' }, null, ['Platform Internal']],
  ],
};

const gatewayOnlyRoutes = [
  ['get', '/tenants', 'List active tenants', null, 'public', {}, 'Tenant', ['Tenants']],
  ['get', '/tenants/{slug}', 'Get active tenant metadata by slug', null, 'public', {}, 'Tenant', ['Tenants']],
  ['post', '/auth/login', 'Unified authentication for USER (global), ADMIN (tenant-bound), and SUPER_ADMIN (platform) (demo password: password)', { email: 'string', password: 'string' }, 'public', {}, 'AuthSession', ['Authentication']],
  ['post', '/auth/register', 'Register global customer account (USER, tenant_id=null)', { name: 'string', email: 'string', password: 'string', password_confirmation: 'string' }, 'public', {}, 'AuthSession', ['Authentication']],
  ['get', '/auth/me', 'Get authenticated user profile (USER, ADMIN with tenant_id/tenant_slug, or SUPER_ADMIN)', null, 'gateway_user', {}, 'AuthUser', ['Authentication']],
  ['get', '/events', 'Unified marketplace catalog across active tenants (optional tenant_slug filter or X-Tenant-Slug single-tenant mode)', null, 'marketplace_public', { tenant_slug: 'string', q: 'string', search: 'string', category: 'CONCERT|SPORTS|SHOW', from: 'date-time', to: 'date-time', page: 'integer', per_page: 'integer' }, null, ['Events']],
  ['get', '/users/{userId}/bookings', 'Consolidated cross-tenant booking history for global USER owner (enriched with tenant metadata)', null, 'marketplace_user', {}, null, ['Bookings']],
  ['post', '/platform/auth/login', 'Platform SUPER_ADMIN login alias (superadmin@platform.local)', { email: 'string', password: 'string' }, 'platform_public', {}, 'AuthSession', ['Platform Admin']],
  ['get', '/platform/tenants', 'List all registered tenants (SUPER_ADMIN)', null, 'platform_admin', {}, 'Tenant', ['Platform Admin']],
  ['post', '/platform/tenants', 'Create a new tenant with optional initial ADMIN credentials and default organizer bootstrap (SUPER_ADMIN)', createTenantBody, 'platform_admin', {}, 'CreateTenantResponse', ['Platform Admin']],
  ['patch', '/platform/tenants/{tenantId}', 'Update tenant metadata or status ACTIVE/SUSPENDED (SUPER_ADMIN)', updateTenantBody, 'platform_admin', {}, 'Tenant', ['Platform Admin']],
  ['get', '/platform/tenants/{tenantId}/admins', 'List ADMIN accounts registered for a tenant without password hashes (SUPER_ADMIN)', null, 'platform_admin', {}, 'TenantAdminSummary', ['Platform Admin']],
  ['post', '/platform/tenants/{tenantId}/admins', 'Provision an additional ADMIN account for an existing tenant and ensure default organizer bootstrap (SUPER_ADMIN)', { name: 'string', email: 'email', password: 'string' }, 'platform_admin', {}, 'TenantAdminSummary', ['Platform Admin']],
  ['get', '/platform/metrics/overview', 'Global platform metrics and per-tenant breakdown (SUPER_ADMIN)', null, 'platform_admin', {}, 'PlatformMetricsOverview', ['Platform Admin']],
  ['get', '/platform/tenants/{tenantId}/metrics', 'Detailed platform metrics for a single tenant (SUPER_ADMIN)', null, 'platform_admin', {}, 'TenantMetricsDetail', ['Platform Admin']],
];

const schemas = {
  ProblemDetails: {
    type: 'object',
    required: ['type', 'title', 'status', 'detail'],
    description: 'RFC 7807 Problem Details error payload. Multitenant & role error types include: tenant-required (400), tenant-header-conflict (400), tenant-not-found (404), tenant-suspended (403), tenant-mismatch (403), role-forbidden-purchase (403), and role-forbidden (403).',
    properties: {
      type: { type: 'string', format: 'uri', example: 'https://ticketing.local/errors/role-forbidden-purchase' },
      title: { type: 'string', example: 'Role Forbidden Purchase' },
      status: { type: 'integer', example: 403 },
      detail: { type: 'string', example: 'Accounts with role ADMIN or SUPER_ADMIN cannot purchase, reserve, or pay for tickets.' },
      instance: { type: 'string', example: '/api/v1/bookings' },
      correlation_id: { type: 'string', format: 'uuid' },
      errors: { type: 'object' },
    },
  },
  Tenant: {
    type: 'object',
    required: ['id', 'slug', 'name', 'status', 'branding'],
    properties: {
      id: { type: 'string', format: 'uuid', example: '10000000-0000-4000-8000-000000000001' },
      slug: { type: 'string', example: 'luna-live' },
      name: { type: 'string', example: 'Luna Live Entertainment' },
      status: { type: 'string', enum: ['ACTIVE', 'SUSPENDED'] },
      branding: { type: 'object' },
    },
  },
  CreateTenantAdminInput: {
    type: 'object',
    required: ['email', 'password'],
    properties: {
      name: { type: 'string', nullable: true, example: 'Admin Teatro Sol' },
      email: { type: 'string', format: 'email', example: 'admin@teatro-sol.test' },
      password: { type: 'string', example: 'SolPass2026!' },
    },
  },
  TenantAdminSummary: {
    type: 'object',
    required: ['id', 'name', 'email', 'role', 'tenant_id', 'tenant_slug'],
    properties: {
      id: { type: 'string', format: 'uuid' },
      name: { type: 'string', example: 'Admin Teatro Sol' },
      email: { type: 'string', format: 'email', example: 'admin@teatro-sol.test' },
      role: { type: 'string', enum: ['ADMIN'] },
      tenant_id: { type: 'string', format: 'uuid', nullable: true },
      tenant_slug: { type: 'string', nullable: true, example: 'teatro-sol' },
      tenant_name: { type: 'string', nullable: true, example: 'Teatro Sol' },
      created_at: { type: 'string', format: 'date-time', nullable: true },
    },
  },
  CreateTenantResponse: {
    type: 'object',
    required: ['data'],
    description: 'Created tenant record along with optional initial TenantAdminSummary when admin credentials were provided.',
    properties: {
      data: { $ref: '#/components/schemas/Tenant' },
      admin: { $ref: '#/components/schemas/TenantAdminSummary' },
    },
  },
  Organizer: {
    type: 'object',
    required: ['id', 'tenant_id', 'name', 'contact_email'],
    properties: {
      id: { type: 'string', format: 'uuid' },
      tenant_id: { type: 'string', format: 'uuid' },
      name: { type: 'string', example: 'Teatro Sol' },
      contact_email: { type: 'string', format: 'email', nullable: true, example: 'admin@teatro-sol.test' },
    },
  },
  AuthUser: {
    type: 'object',
    required: ['id', 'name', 'email', 'role', 'tenant_id', 'tenant_slug'],
    properties: {
      id: { type: 'string', format: 'uuid' },
      name: { type: 'string' },
      email: { type: 'string', format: 'email' },
      role: { type: 'string', enum: ['USER', 'ADMIN', 'SUPER_ADMIN'] },
      tenant_id: { type: 'string', format: 'uuid', nullable: true },
      tenant_slug: { type: 'string', nullable: true, example: 'luna-live' },
    },
  },
  AuthSession: {
    type: 'object',
    required: ['token', 'token_type', 'expires_in', 'user'],
    properties: {
      token: { type: 'string' },
      token_type: { type: 'string', example: 'Bearer' },
      expires_in: { type: 'integer', example: 3600 },
      user: { $ref: '#/components/schemas/AuthUser' },
    },
  },
  Event: {
    type: 'object',
    required: ['id', 'tenant_id', 'organizer_id', 'title', 'category', 'venue_name', 'venue_address', 'starts_at', 'ends_at', 'status'],
    properties: {
      id: { type: 'string', format: 'uuid' },
      tenant_id: { type: 'string', format: 'uuid' },
      organizer_id: { type: 'string', format: 'uuid' },
      title: { type: 'string' },
      description: { type: 'string', nullable: true },
      image_url: { type: 'string', nullable: true },
      category: { type: 'string', enum: ['CONCERT', 'SPORTS', 'SHOW'] },
      venue_name: { type: 'string' },
      venue_address: { type: 'string' },
      starts_at: { type: 'string', format: 'date-time' },
      ends_at: { type: 'string', format: 'date-time' },
      status: { type: 'string', enum: ['DRAFT', 'PUBLISHED', 'CANCELLED', 'COMPLETED'] },
      total_capacity: { type: 'integer' },
    },
  },
  Booking: {
    type: 'object',
    required: ['id', 'tenant_id', 'user_id', 'event_id', 'status', 'total_amount_cents', 'currency'],
    properties: {
      id: { type: 'string', format: 'uuid' },
      tenant_id: { type: 'string', format: 'uuid' },
      user_id: { type: 'string', format: 'uuid' },
      event_id: { type: 'string', format: 'uuid' },
      status: { type: 'string', enum: ['PENDING', 'CONFIRMED', 'CANCELLED', 'EXPIRED'] },
      total_amount_cents: { type: 'integer' },
      currency: { type: 'string', example: 'USD' },
      expires_at: { type: 'string', format: 'date-time' },
      confirmed_at: { type: 'string', format: 'date-time', nullable: true },
      cancelled_at: { type: 'string', format: 'date-time', nullable: true },
      cancellation_reason: { type: 'string', nullable: true },
    },
  },
  Ticket: {
    type: 'object',
    required: ['id', 'tenant_id', 'booking_id', 'ticket_code', 'event_id', 'status', 'qr_payload', 'issued_at'],
    properties: {
      id: { type: 'string', format: 'uuid' },
      tenant_id: { type: 'string', format: 'uuid' },
      booking_id: { type: 'string', format: 'uuid' },
      ticket_code: { type: 'string', example: 'TKT-2026-9F3A2C1B' },
      event_id: { type: 'string', format: 'uuid' },
      section_name: { type: 'string' },
      row_label: { type: 'string' },
      seat_number: { type: 'integer' },
      status: { type: 'string', enum: ['ISSUED', 'VOIDED'] },
      qr_payload: { type: 'string', description: '6-segment HMAC-signed QR payload: tenant_id|ticket_code|event_id|seat_id|issued_at|hmac_sha256' },
      issued_at: { type: 'string', format: 'date-time' },
    },
  },
  Payment: {
    type: 'object',
    required: ['id', 'tenant_id', 'booking_id', 'user_id', 'amount_cents', 'currency', 'payment_method', 'status'],
    properties: {
      id: { type: 'string', format: 'uuid' },
      tenant_id: { type: 'string', format: 'uuid' },
      booking_id: { type: 'string', format: 'uuid' },
      user_id: { type: 'string', format: 'uuid' },
      amount_cents: { type: 'integer' },
      currency: { type: 'string', example: 'USD' },
      payment_method: { type: 'string', enum: ['SIMULATED_CARD', 'SIMULATED_WALLET', 'SIMULATED_TRANSFER'] },
      status: { type: 'string', enum: ['PENDING', 'APPROVED', 'REJECTED'] },
      provider_reference: { type: 'string' },
      failure_reason: { type: 'string', nullable: true },
      processed_at: { type: 'string', format: 'date-time', nullable: true },
    },
  },
  AdminBookingSummary: {
    type: 'object',
    required: ['id', 'tenant_id', 'event_id', 'buyer', 'seats_summary', 'status', 'total_amount_cents', 'currency'],
    properties: {
      id: { type: 'string', format: 'uuid' },
      tenant_id: { type: 'string', format: 'uuid' },
      event_id: { type: 'string', format: 'uuid' },
      buyer: { type: 'object' },
      seats_summary: { type: 'object' },
      status: { type: 'string', enum: ['PENDING', 'CONFIRMED', 'CANCELLED', 'EXPIRED'] },
      total_amount_cents: { type: 'integer' },
      currency: { type: 'string', example: 'USD' },
      expires_at: { type: 'string', format: 'date-time' },
      created_at: { type: 'string', format: 'date-time' },
    },
  },
  AdminEventTicket: {
    type: 'object',
    required: ['id', 'tenant_id', 'ticket_code', 'status', 'issued_at', 'seat', 'booking'],
    properties: {
      id: { type: 'string', format: 'uuid' },
      tenant_id: { type: 'string', format: 'uuid' },
      ticket_code: { type: 'string' },
      status: { type: 'string', enum: ['ISSUED', 'VOIDED'] },
      issued_at: { type: 'string', format: 'date-time' },
      seat: { type: 'object' },
      booking: { type: 'object' },
    },
  },
  PlatformMetricsOverview: {
    type: 'object',
    required: ['generated_at', 'summary', 'tenants'],
    properties: {
      generated_at: { type: 'string', format: 'date-time' },
      summary: { type: 'object' },
      tenants: { type: 'array', items: { type: 'object' } },
    },
  },
  TenantMetricsDetail: {
    type: 'object',
    required: ['generated_at', 'tenant', 'events', 'seats', 'bookings', 'tickets', 'payments'],
    properties: {
      generated_at: { type: 'string', format: 'date-time' },
      tenant: { $ref: '#/components/schemas/Tenant' },
      events: { type: 'object' },
      seats: { type: 'object' },
      bookings: { type: 'object' },
      tickets: { type: 'object' },
      payments: { type: 'object' },
    },
  },
};

const quote = (value) => "'" + String(value).replaceAll('\\', '\\\\').replaceAll("'", "\\'") + "'";
const list = (values) => '[' + values.map(quote).join(', ') + ']';

function phpSchemaArgs(type) {
  const normalized = type.replace(/^\?/, '');
  if (normalized.startsWith('ref:')) {
    const schemaName = normalized.slice(4);
    return `ref: ${quote(`#/components/schemas/${schemaName}`)}`;
  }
  if (normalized === 'uuid[]') {
    return "type: 'array', minItems: 1, maxItems: 10, items: new OA\\Items(type: 'string', format: 'uuid')";
  }
  if (normalized === 'uuid' || normalized === 'date-time' || normalized === 'email') {
    return `type: 'string', format: ${quote(normalized)}`;
  }
  if (normalized === 'integer') {
    return "type: 'integer', minimum: 1";
  }
  if (normalized === 'object') {
    return "type: 'object'";
  }
  if (normalized.includes('|') || normalized === 'USD') {
    return `type: 'string', enum: ${list(normalized.split('|'))}`;
  }
  return "type: 'string'";
}

function jsonSchema(value) {
  const type = value.replace(/^\?/, '');
  if (type.startsWith('ref:')) {
    const schemaName = type.slice(4);
    return { $ref: `#/components/schemas/${schemaName}` };
  }
  if (type === 'uuid[]') {
    return { type: 'array', minItems: 1, maxItems: 10, items: { type: 'string', format: 'uuid' } };
  }
  if (type === 'uuid' || type === 'date-time' || type === 'email') {
    return { type: 'string', format: type };
  }
  if (type === 'integer') {
    return { type: 'integer', minimum: 1 };
  }
  if (type === 'object') {
    return { type: 'object' };
  }
  if (type.includes('|') || type === 'USD') {
    return { type: 'string', enum: type.split('|') };
  }
  return { type: 'string' };
}

function phpPropertyFromJson(name, prop) {
  const parts = [`property: ${quote(name)}`];
  if (prop.$ref) {
    parts.push(`ref: ${quote(prop.$ref)}`);
    return `new OA\\Property(${parts.join(', ')})`;
  }
  parts.push(`type: ${quote(prop.type)}`);
  if (prop.format) parts.push(`format: ${quote(prop.format)}`);
  if (prop.nullable) parts.push('nullable: true');
  if (prop.enum) parts.push(`enum: ${list(prop.enum)}`);
  if (prop.example !== undefined) {
    parts.push(`example: ${typeof prop.example === 'number' ? prop.example : quote(prop.example)}`);
  }
  if (prop.description) parts.push(`description: ${quote(prop.description)}`);
  if (prop.items) {
    parts.push(`items: new OA\\Items(type: ${quote(prop.items.type)})`);
  }
  return `new OA\\Property(${parts.join(', ')})`;
}

function renderPhpSchemas(schemaMap) {
  return Object.entries(schemaMap).map(([name, def]) => {
    const props = Object.entries(def.properties).map(([propName, prop]) => phpPropertyFromJson(propName, prop)).join(', ');
    const args = [
      `schema: ${quote(name)}`,
      `type: ${quote(def.type)}`,
      ...(def.required ? [`required: ${list(def.required)}`] : []),
      ...(def.description ? [`description: ${quote(def.description)}`] : []),
      `properties: [${props}]`,
    ];
    return `#[OA\\Schema(${args.join(', ')})]`;
  }).join('\n');
}

function responseCodesFor(method, route, access) {
  const isIdempotent = access === 'tenant_customer_idempotent';
  const isBootstrap = route === '/internal/tenants/bootstrap';
  const success = method === 'post' && (route === '/events' || route.endsWith('/sections') || route === '/auth/register' || route === '/platform/tenants' || route.endsWith('/admins') || isBootstrap || isIdempotent) ? 201 : 200;
  const codes = [success];
  if (method === 'delete') codes.push(204);
  if (isIdempotent || isBootstrap) codes.push(200);
  codes.push(400, 401, 403, 404, 409, 422, 503);
  return { success, codes: [...new Set(codes)] };
}

function errorDescription(code) {
  switch (code) {
    case 400:
      return 'RFC 7807 Problem Details (tenant-required, tenant-header-conflict, invalid-idempotency-key)';
    case 401:
      return 'RFC 7807 Problem Details (unauthorized)';
    case 403:
      return 'RFC 7807 Problem Details (tenant-suspended, tenant-mismatch, role-forbidden-purchase, role-forbidden)';
    case 404:
      return 'RFC 7807 Problem Details (tenant-not-found, resource-not-found)';
    case 409:
      return 'RFC 7807 Problem Details (conflict, idempotency-conflict, tenant-already-exists, email-already-registered)';
    case 422:
      return 'RFC 7807 Problem Details (validation-failed)';
    case 503:
      return 'RFC 7807 Problem Details (service-unavailable, lock-timeout)';
    default:
      return 'RFC 7807 Problem Details';
  }
}

const gatewayOverrideKeys = new Set(gatewayOnlyRoutes.map(([m, r]) => `${m}:${r}`));
const gatewayProxiedContracts = Object.values(serviceContracts)
  .flat()
  .filter((row) => !['internal', 'internal_platform', 'internal_marketplace'].includes(row[4]) && !gatewayOverrideKeys.has(`${row[0]}:${row[1]}`));

const configs = [
  ...Object.entries(serviceContracts),
  ['api-gateway', [...gatewayOnlyRoutes, ...gatewayProxiedContracts]],
];

for (const [service, rows] of configs) {
  const gateway = service === 'api-gateway';
  const spec = {
    openapi: '3.1.0',
    info: {
      title: `Butaca · ${service}`,
      version: '1.0.0',
      description: 'Unified multitenant marketplace event ticketing API with PostgreSQL RLS isolation, SECURITY DEFINER marketplace views, RBAC enforcement, and RFC 7807 error contracts.',
    },
    servers: [{ url: '/' }],
    paths: {},
    components: {
      securitySchemes: {
        bearerAuth: { type: 'http', scheme: 'bearer' },
        internalToken: { type: 'apiKey', in: 'header', name: 'X-Internal-Service-Token' },
      },
      schemas,
    },
  };

  let php = `<?php\n\nnamespace App\\OpenApi;\n\nuse OpenApi\\Attributes as OA;\n\n#[OA\\Info(title: ${quote('Butaca · ' + service)}, version: '1.0.0', description: 'Unified multitenant marketplace event ticketing API with PostgreSQL RLS isolation, SECURITY DEFINER marketplace views, RBAC enforcement, and RFC 7807 error contracts.')]\n#[OA\\Server(url: '/')]\n#[OA\\SecurityScheme(securityScheme: 'bearerAuth', type: 'http', scheme: 'bearer')]\n#[OA\\SecurityScheme(securityScheme: 'internalToken', type: 'apiKey', in: 'header', name: 'X-Internal-Service-Token')]\n${renderPhpSchemas(schemas)}\nclass ApiSpec\n{\n`;

  rows.forEach(([method, route, summary, body, access, query = {}, responseSchema = null, tags = []], index) => {
    const isInternal = ['internal', 'internal_platform', 'internal_marketplace'].includes(access);
    const isTenantScoped = !['public', 'gateway_user', 'platform_public', 'platform_admin', 'internal_platform', 'internal_marketplace'].includes(access);
    const isIdempotent = access === 'tenant_customer_idempotent';
    const requiresUser = ['gateway_user', 'marketplace_user', 'tenant_user', 'tenant_customer', 'tenant_customer_idempotent', 'tenant_admin'].includes(access);
    const requiresBearer = gateway && ['gateway_user', 'marketplace_user', 'tenant_user', 'tenant_customer', 'tenant_customer_idempotent', 'tenant_admin', 'platform_admin'].includes(access);

    const phpParams = [];
    const jsonParams = [];

    for (const [, name] of route.matchAll(/\{(\w+)\}/g)) {
      const isUuid = !['ticketCode', 'slug'].includes(name);
      phpParams.push(`new OA\\Parameter(name: ${quote(name)}, in: 'path', required: true, schema: new OA\\Schema(type: 'string'${isUuid ? ", format: 'uuid'" : ''}))`);
      jsonParams.push({ name, in: 'path', required: true, schema: { type: 'string', ...(isUuid ? { format: 'uuid' } : {}) } });
    }

    if (isTenantScoped) {
      if (gateway) {
        const slugDesc = 'Optional tenant slug identifier (e.g. luna-live, arena-pro). Omit for unified marketplace mode or contextual auto-resolution by event/booking/payment/ticket or ADMIN token.';
        phpParams.push(`new OA\\Parameter(name: 'X-Tenant-Slug', in: 'header', required: false, description: ${quote(slugDesc)}, schema: new OA\\Schema(type: 'string'), example: 'luna-live')`);
        jsonParams.push({ name: 'X-Tenant-Slug', in: 'header', required: false, description: slugDesc, schema: { type: 'string' }, example: 'luna-live' });
      } else {
        phpParams.push("new OA\\Parameter(name: 'X-Tenant-Id', in: 'header', required: true, description: 'Trusted tenant UUID propagated by api-gateway.', schema: new OA\\Schema(type: 'string', format: 'uuid'))");
        jsonParams.push({ name: 'X-Tenant-Id', in: 'header', required: true, description: 'Trusted tenant UUID propagated by api-gateway.', schema: { type: 'string', format: 'uuid' } });
        phpParams.push("new OA\\Parameter(name: 'X-Tenant-Slug', in: 'header', required: false, description: 'Optional tenant slug propagated by api-gateway.', schema: new OA\\Schema(type: 'string'), example: 'luna-live')");
        jsonParams.push({ name: 'X-Tenant-Slug', in: 'header', required: false, description: 'Optional tenant slug propagated by api-gateway.', schema: { type: 'string' }, example: 'luna-live' });
      }
    }

    phpParams.push("new OA\\Parameter(name: 'X-Correlation-Id', in: 'header', required: false, schema: new OA\\Schema(type: 'string', format: 'uuid'))");
    jsonParams.push({ name: 'X-Correlation-Id', in: 'header', schema: { type: 'string', format: 'uuid' } });

    for (const [name, type] of Object.entries(query)) {
      phpParams.push(`new OA\\Parameter(name: ${quote(name)}, in: 'query', required: false, schema: new OA\\Schema(${phpSchemaArgs(type)}))`);
      jsonParams.push({ name, in: 'query', schema: jsonSchema(type) });
    }

    if (isIdempotent) {
      phpParams.push("new OA\\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\\Schema(type: 'string', maxLength: 128), example: 'intent-001')");
      jsonParams.push({ name: 'Idempotency-Key', in: 'header', required: true, schema: { type: 'string', maxLength: 128 }, example: 'intent-001' });
    }

    if (!gateway && requiresUser && service !== 'events-service') {
      phpParams.push("new OA\\Parameter(name: 'X-User-Id', in: 'header', required: true, schema: new OA\\Schema(type: 'string', format: 'uuid'))");
      phpParams.push("new OA\\Parameter(name: 'X-User-Role', in: 'header', required: false, schema: new OA\\Schema(type: 'string', enum: ['USER', 'ADMIN', 'SUPER_ADMIN']))");
      jsonParams.push({ name: 'X-User-Id', in: 'header', required: true, schema: { type: 'string', format: 'uuid' } });
      jsonParams.push({ name: 'X-User-Role', in: 'header', schema: { type: 'string', enum: ['USER', 'ADMIN', 'SUPER_ADMIN'] } });
    } else if (!gateway && service === 'events-service' && access === 'tenant_admin') {
      phpParams.push("new OA\\Parameter(name: 'X-User-Id', in: 'header', required: true, schema: new OA\\Schema(type: 'string', format: 'uuid'))");
      phpParams.push("new OA\\Parameter(name: 'X-User-Role', in: 'header', required: true, schema: new OA\\Schema(type: 'string', enum: ['ADMIN']))");
      jsonParams.push({ name: 'X-User-Id', in: 'header', required: true, schema: { type: 'string', format: 'uuid' } });
      jsonParams.push({ name: 'X-User-Role', in: 'header', required: true, schema: { type: 'string', enum: ['ADMIN'] } });
    }

    const securityPhp = isInternal
      ? "[['internalToken' => []]]"
      : requiresBearer
        ? "[['bearerAuth' => []]]"
        : '[]';

    const securityJson = isInternal
      ? [{ internalToken: [] }]
      : requiresBearer
        ? [{ bearerAuth: [] }]
        : [];

    const { codes } = responseCodesFor(method, route, access);

    const jsonResponses = Object.fromEntries(codes.map((code) => {
      if (code < 300) {
        const entry = { description: code === 204 ? 'No Content' : 'Success' };
        if (responseSchema && code !== 204) {
          entry.content = { 'application/json': { schema: { $ref: `#/components/schemas/${responseSchema}` } } };
        }
        return [code, entry];
      }
      return [
        code,
        {
          description: errorDescription(code),
          content: { 'application/problem+json': { schema: { $ref: '#/components/schemas/ProblemDetails' } } },
        },
      ];
    }));

    const phpResponses = codes.map((code) => {
      if (code < 300) {
        const desc = code === 204 ? 'No Content' : 'Success';
        if (responseSchema && code !== 204) {
          return `new OA\\Response(response: ${code}, description: ${quote(desc)}, content: new OA\\JsonContent(ref: ${quote(`#/components/schemas/${responseSchema}`)}))`;
        }
        return `new OA\\Response(response: ${code}, description: ${quote(desc)})`;
      }
      return `new OA\\Response(response: ${code}, description: ${quote(errorDescription(code))}, content: new OA\\MediaType(mediaType: 'application/problem+json', schema: new OA\\Schema(ref: '#/components/schemas/ProblemDetails')))`;
    });

    const operation = {
      summary,
      tags,
      operationId: `${service.replaceAll('-', '_')}_${index}`,
      security: securityJson,
      parameters: jsonParams,
      responses: jsonResponses,
    };

    let requestBodyPhp = '';
    if (body) {
      const requiredFields = Object.keys(body).filter((k) => !body[k].startsWith('?'));
      operation.requestBody = {
        required: true,
        content: {
          'application/json': {
            schema: {
              type: 'object',
              required: requiredFields,
              properties: Object.fromEntries(Object.entries(body).map(([k, v]) => [k, jsonSchema(v)])),
            },
          },
        },
      };
      requestBodyPhp = `, requestBody: new OA\\RequestBody(required: true, content: new OA\\JsonContent(type: 'object', required: ${list(requiredFields)}, properties: [${Object.entries(body).map(([name, type]) => `new OA\\Property(property: ${quote(name)}, ${phpSchemaArgs(type)})`).join(', ')}]))`;
    }

    (spec.paths[`/api/v1${route}`] ??= {})[method] = operation;

    const tagArg = tags.length > 0 ? `, tags: ${list(tags)}` : '';
    php += `    #[OA\\${method[0].toUpperCase() + method.slice(1)}(path: ${quote('/api/v1' + route)}, summary: ${quote(summary)}${tagArg}, security: ${securityPhp}, parameters: [${phpParams.join(', ')}]${requestBodyPhp}, responses: [${phpResponses.join(', ')}])]\n    public function operation${index}(): void {}\n\n`;
  });

  php += '}\n';
  const root = `services/${service}`;
  fs.mkdirSync(`${root}/app/OpenApi`, { recursive: true });
  fs.writeFileSync(`${root}/app/OpenApi/ApiSpec.php`, php);
  fs.mkdirSync('docs/openapi', { recursive: true });
  fs.writeFileSync(`docs/openapi/${service}.json`, JSON.stringify(spec, null, 2) + '\n');
  fs.mkdirSync(`${root}/storage/api-docs`, { recursive: true });
  fs.writeFileSync(`${root}/storage/api-docs/api-docs.json`, JSON.stringify(spec, null, 2) + '\n');
  fs.writeFileSync(
    `${root}/config/l5-swagger.php`,
    `<?php\n$config = require base_path('vendor/darkaonline/l5-swagger/config/l5-swagger.php');\n$config['documentations']['default']['api']['title'] = ${quote('Butaca · ' + service)};\n$config['documentations']['default']['routes']['api'] = 'api/docs';\n$config['documentations']['default']['paths']['annotations'] = [base_path('app/OpenApi')];\n$config['defaults']['scanOptions']['open_api_spec_version'] = '3.1.0';\n$config['defaults']['scanOptions']['mode'] = 'classic';\nreturn $config;\n`,
  );
}

console.log('OpenAPI contracts updated for all five services.');
