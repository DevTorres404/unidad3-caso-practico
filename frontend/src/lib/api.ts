import type {
  AdminBookingSummary,
  AdminEventTicketsResponse,
  BookingStatus,
  Category,
  Envelope,
  EventStatus,
  Organizer,
  Page,
  PlatformMetricsOverview,
  Problem,
  Section,
  Tenant,
  TenantAdminSummary,
  TenantBranding,
  TenantMetricsDetail,
  TenantStatus,
  TicketEvent,
  User,
} from "./models";
import { clearSession, readSession } from "./session";
import { normalizeTenantSlug } from "./tenant";

export class ApiError extends Error {
  constructor(
    public status: number,
    message: string,
    public problem?: Problem,
    public retryAfter?: number,
  ) {
    super(message);
  }
}

export type ApiScope = "tenant" | "platform" | "public";

export interface ApiOptions extends Omit<RequestInit, "body"> {
  body?: unknown;
  authenticated?: boolean;
  idempotencyKey?: string;
  tenantSlug?: string | null;
  scope?: ApiScope;
}

export interface AuthResponse {
  token: string;
  token_type: string;
  expires_in: number;
  user: User;
}

export function retryDelay(
  value: string | null,
  now = Date.now(),
): number | undefined {
  if (!value) return;
  const seconds = /^\d+$/.test(value)
    ? Number(value)
    : (Date.parse(value) - now) / 1000;
  return Number.isFinite(seconds) ? Math.max(0, Math.ceil(seconds)) : undefined;
}

function problemErrorCode(problem?: Problem): string {
  const type = problem?.type;
  if (typeof type !== "string" || !type) return "";
  const segment = type.split("/").pop();
  return segment ?? "";
}

const PROBLEM_MESSAGES: Record<string, string> = {
  "tenant-required":
    "No se especificó la organización de la solicitud. Selecciona una organización para continuar.",
  "tenant-header-conflict":
    "El dominio y la organización indicada no coinciden.",
  "tenant-not-found": "No encontramos la organización solicitada.",
  "tenant-suspended":
    "Esta organización está suspendida temporalmente y no admite operaciones.",
  "tenant-mismatch":
    "No tienes autorización para operar sobre los recursos de otra organización.",
  "role-forbidden-purchase":
    "Las cuentas de administrador no pueden comprar, reservar ni pagar entradas.",
  "role-forbidden":
    "Tu rol actual no tiene permisos para acceder a este recurso.",
  "tenant-already-exists":
    "Ya existe una organización registrada con ese identificador (slug).",
  "email-already-registered":
    "Ese correo electrónico ya está registrado en la plataforma.",
};

export async function api<T>(
  path: string,
  {
    body,
    authenticated = false,
    idempotencyKey,
    tenantSlug,
    scope: _scope,
    ...options
  }: ApiOptions = {},
): Promise<T> {
  void _scope;
  if (
    !path.startsWith("/") ||
    path.startsWith("//") ||
    path.includes("..") ||
    path.includes("://")
  ) {
    throw new Error("Ruta API inválida");
  }

  const resolvedSlug = normalizeTenantSlug(tenantSlug);
  const headers = new Headers(options.headers);
  headers.set("Accept", "application/json");
  headers.set("X-Correlation-Id", crypto.randomUUID());
  if (resolvedSlug) {
    headers.set("X-Tenant-Slug", resolvedSlug);
  }
  if (body !== undefined) headers.set("Content-Type", "application/json");
  if (idempotencyKey) headers.set("Idempotency-Key", idempotencyKey);

  let usedToken: string | undefined;
  if (authenticated) {
    const session = readSession();
    if (!session) throw new ApiError(401, "Inicia sesión para continuar.");
    usedToken = session.token;
    headers.set("Authorization", `Bearer ${session.token}`);
  }

  const timeout = AbortSignal.timeout(15000);
  let response: Response;
  try {
    response = await fetch(`/api/v1${path}`, {
      ...options,
      headers,
      body: body === undefined ? undefined : JSON.stringify(body),
      cache: "no-store",
      signal: options.signal
        ? AbortSignal.any([options.signal, timeout])
        : timeout,
    });
  } catch (error) {
    if (options.signal?.aborted) throw error;
    throw new ApiError(
      0,
      "No se pudo conectar. Vuelve a intentarlo; conservaremos tu solicitud para evitar duplicados.",
    );
  }

  const payload =
    response.status === 204
      ? undefined
      : ((await response.json().catch(() => undefined)) as Problem | undefined);

  if (!response.ok) {
    const code = problemErrorCode(payload);

    if (response.status === 401 && authenticated) {
      if (readSession()?.token === usedToken) {
        clearSession();
      }
    }

    const messages: Record<number, string> = {
      400: "La solicitud no es válida.",
      401: "Tu sesión no es válida. Inicia sesión nuevamente.",
      403: "No tienes permiso para realizar esta acción.",
      404: "No encontramos este recurso.",
      409: "La operación entró en conflicto con el estado actual. Actualiza antes de continuar.",
      422: "Revisa los datos del formulario.",
      429: "Espera un momento antes de volver a intentarlo.",
      503: "El servicio está ocupado. Inténtalo de nuevo en unos segundos.",
    };

    const message =
      PROBLEM_MESSAGES[code] ??
      messages[response.status] ??
      "No se pudo completar la operación.";

    throw new ApiError(
      response.status,
      message,
      payload,
      retryDelay(response.headers.get("Retry-After")),
    );
  }

  if (response.status !== 204 && payload === undefined)
    throw new ApiError(502, "El servidor devolvió una respuesta no válida.");

  return payload as T;
}

export function errorMessage(error: unknown) {
  return error instanceof Error
    ? error.message
    : "No se pudo completar la operación.";
}

export function login(email: string, password: string): Promise<AuthResponse> {
  return api<AuthResponse>("/auth/login", {
    method: "POST",
    body: { email, password },
  });
}

export function register(
  name: string,
  email: string,
  password: string,
  passwordConfirmation = password,
): Promise<AuthResponse> {
  return api<AuthResponse>("/auth/register", {
    method: "POST",
    body: {
      name,
      email,
      password,
      password_confirmation: passwordConfirmation,
    },
  });
}

export async function listTenants(): Promise<Tenant[]> {
  const response = await api<Envelope<Tenant[]>>("/tenants");
  return response.data;
}

export async function getTenant(slug: string): Promise<Tenant> {
  const response = await api<Envelope<Tenant>>(
    `/tenants/${encodeURIComponent(slug)}`,
  );
  return response.data;
}

function adminTenantSlug(explicit?: string | null): string | null {
  return explicit ?? readSession()?.user.tenant_slug ?? null;
}

export interface EventMutationPayload {
  title: string;
  description?: string | null;
  image_url?: string | null;
  category: Category;
  organizer_id?: string;
  venue_name: string;
  venue_address: string;
  starts_at: string;
  ends_at: string;
  status?: EventStatus;
}

export function createEvent(
  payload: EventMutationPayload,
  tenantSlug?: string | null,
): Promise<Envelope<TicketEvent>> {
  return api<Envelope<TicketEvent>>("/events", {
    method: "POST",
    authenticated: true,
    tenantSlug: adminTenantSlug(tenantSlug),
    body: payload,
  });
}

export function updateEvent(
  eventId: string,
  payload: Partial<EventMutationPayload>,
  tenantSlug?: string | null,
): Promise<Envelope<TicketEvent>> {
  return api<Envelope<TicketEvent>>(`/events/${encodeURIComponent(eventId)}`, {
    method: "PUT",
    authenticated: true,
    tenantSlug: adminTenantSlug(tenantSlug),
    body: payload,
  });
}

export function publishEvent(
  eventId: string,
  payload: Partial<EventMutationPayload> = {},
  tenantSlug?: string | null,
): Promise<Envelope<TicketEvent>> {
  return updateEvent(
    eventId,
    { ...payload, status: "PUBLISHED" },
    tenantSlug,
  );
}

export function cancelEvent(
  eventId: string,
  tenantSlug?: string | null,
): Promise<void> {
  return api<void>(`/events/${encodeURIComponent(eventId)}`, {
    method: "DELETE",
    authenticated: true,
    tenantSlug: adminTenantSlug(tenantSlug),
  });
}

export interface SectionMutationPayload {
  name: string;
  category: Section["category"];
  price_cents: number;
  currency?: string;
  rows_count: number;
  seats_per_row: number;
}

export function createSection(
  eventId: string,
  payload: SectionMutationPayload,
  tenantSlug?: string | null,
): Promise<Envelope<Section>> {
  return api<Envelope<Section>>(
    `/events/${encodeURIComponent(eventId)}/sections`,
    {
      method: "POST",
      authenticated: true,
      tenantSlug: adminTenantSlug(tenantSlug),
      body: { currency: "USD", ...payload },
    },
  );
}

export interface AdminBookingsFilter {
  page?: number;
  per_page?: number;
  event_id?: string;
  status?: BookingStatus | "";
  from?: string;
  to?: string;
}

export function listAdminBookings(
  filters: AdminBookingsFilter = {},
  tenantSlug?: string | null,
): Promise<Page<AdminBookingSummary>> {
  const params = new URLSearchParams();
  if (filters.page) params.set("page", String(filters.page));
  if (filters.per_page) params.set("per_page", String(filters.per_page));
  if (filters.event_id) params.set("event_id", filters.event_id);
  if (filters.status) params.set("status", filters.status);
  if (filters.from) params.set("from", filters.from);
  if (filters.to) params.set("to", filters.to);
  const qs = params.toString();
  return api<Page<AdminBookingSummary>>(
    `/admin/bookings${qs ? `?${qs}` : ""}`,
    {
      authenticated: true,
      tenantSlug: adminTenantSlug(tenantSlug),
    },
  );
}

export interface AdminEventTicketsFilter {
  page?: number;
  per_page?: number;
  status?: "ISSUED" | "VOIDED" | "";
}

export function listAdminEventTickets(
  eventId: string,
  filters: AdminEventTicketsFilter = {},
  tenantSlug?: string | null,
): Promise<AdminEventTicketsResponse> {
  const params = new URLSearchParams();
  if (filters.page) params.set("page", String(filters.page));
  if (filters.per_page) params.set("per_page", String(filters.per_page));
  if (filters.status) params.set("status", filters.status);
  const qs = params.toString();
  return api<AdminEventTicketsResponse>(
    `/admin/events/${encodeURIComponent(eventId)}/tickets${qs ? `?${qs}` : ""}`,
    {
      authenticated: true,
      tenantSlug: adminTenantSlug(tenantSlug),
    },
  );
}

export function platformLogin(
  email: string,
  password: string,
): Promise<AuthResponse> {
  return login(email, password);
}

export async function listPlatformTenants(): Promise<Tenant[]> {
  const response = await api<Envelope<Tenant[]>>("/platform/tenants", {
    authenticated: true,
  });
  return response.data;
}

export interface CreateTenantAdminPayload {
  name: string;
  email: string;
  password: string;
}

export interface CreateTenantPayload {
  slug: string;
  name: string;
  status?: TenantStatus;
  branding?: Partial<TenantBranding>;
  admin?: CreateTenantAdminPayload;
}

export interface CreateTenantResponse {
  data: Tenant;
  admin?: TenantAdminSummary | null;
}

export function createPlatformTenant(
  payload: CreateTenantPayload,
): Promise<CreateTenantResponse> {
  return api<CreateTenantResponse>("/platform/tenants", {
    method: "POST",
    authenticated: true,
    body: payload,
  });
}

export async function listPlatformTenantAdmins(
  tenantId: string,
): Promise<TenantAdminSummary[]> {
  const response = await api<Envelope<TenantAdminSummary[]>>(
    `/platform/tenants/${encodeURIComponent(tenantId)}/admins`,
    { authenticated: true },
  );
  return Array.isArray(response?.data) ? response.data : [];
}

export async function createPlatformTenantAdmin(
  tenantId: string,
  payload: CreateTenantAdminPayload,
): Promise<TenantAdminSummary> {
  const response = await api<Envelope<TenantAdminSummary>>(
    `/platform/tenants/${encodeURIComponent(tenantId)}/admins`,
    {
      method: "POST",
      authenticated: true,
      body: payload,
    },
  );
  return response.data;
}

export async function listOrganizers(
  tenantSlug?: string | null,
): Promise<Organizer[]> {
  const response = await api<Envelope<Organizer[]>>("/organizers", {
    authenticated: true,
    tenantSlug: adminTenantSlug(tenantSlug),
  });
  return Array.isArray(response?.data) ? response.data : [];
}

export interface UpdateTenantPayload {
  name?: string;
  status?: TenantStatus;
  branding?: Partial<TenantBranding>;
}

export async function updatePlatformTenant(
  tenantId: string,
  payload: UpdateTenantPayload,
): Promise<Tenant> {
  const response = await api<Envelope<Tenant>>(
    `/platform/tenants/${encodeURIComponent(tenantId)}`,
    {
      method: "PATCH",
      authenticated: true,
      body: payload,
    },
  );
  return response.data;
}

export function getPlatformMetricsOverview(): Promise<PlatformMetricsOverview> {
  return api<PlatformMetricsOverview>("/platform/metrics/overview", {
    authenticated: true,
  });
}

export function getPlatformTenantMetrics(
  tenantId: string,
): Promise<TenantMetricsDetail> {
  return api<TenantMetricsDetail>(
    `/platform/tenants/${encodeURIComponent(tenantId)}/metrics`,
    {
      authenticated: true,
    },
  );
}
