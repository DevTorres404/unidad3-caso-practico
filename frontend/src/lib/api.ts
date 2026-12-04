import type {
  AdminBookingSummary,
  AdminEventTicketsResponse,
  BookingStatus,
  Envelope,
  Page,
  PlatformMetricsOverview,
  Problem,
  Tenant,
  TenantBranding,
  TenantMetricsDetail,
  TenantStatus,
  User,
} from "./models";
import {
  readPlatformSession,
  readSession,
  savePlatformSession,
  saveSession,
} from "./session";
import { getActiveTenantSlug, normalizeTenantSlug } from "./tenant";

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

function inferScope(path: string, explicit?: ApiScope): ApiScope {
  if (explicit) return explicit;
  if (path === "/platform" || path.startsWith("/platform/")) return "platform";
  if (path === "/tenants" || path.startsWith("/tenants/")) return "public";
  return "tenant";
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
    "Tu sesión pertenece a otra organización. Inicia sesión nuevamente en esta organización.",
  "role-forbidden-purchase":
    "Las cuentas de administrador no pueden comprar, reservar ni pagar entradas.",
  "role-forbidden":
    "Tu rol actual no tiene permisos para acceder a este recurso.",
  "tenant-already-exists":
    "Ya existe una organización registrada con ese identificador (slug).",
};

export async function api<T>(
  path: string,
  {
    body,
    authenticated = false,
    idempotencyKey,
    tenantSlug,
    scope: explicitScope,
    ...options
  }: ApiOptions = {},
): Promise<T> {
  if (
    !path.startsWith("/") ||
    path.startsWith("//") ||
    path.includes("..") ||
    path.includes("://")
  )
    throw new Error("Ruta API inválida");

  const scope = inferScope(path, explicitScope);
  const resolvedSlug =
    scope === "tenant"
      ? (normalizeTenantSlug(tenantSlug) ?? getActiveTenantSlug())
      : null;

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
    if (scope === "platform") {
      const platformSession = readPlatformSession();
      if (!platformSession)
        throw new ApiError(
          401,
          "Inicia sesión en la consola de plataforma para continuar.",
        );
      usedToken = platformSession.token;
      headers.set("Authorization", `Bearer ${platformSession.token}`);
    } else {
      const session = readSession(resolvedSlug);
      if (!session) throw new ApiError(401, "Inicia sesión para continuar.");
      usedToken = session.token;
      headers.set("Authorization", `Bearer ${session.token}`);
    }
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
      if (scope === "platform") {
        if (readPlatformSession()?.token === usedToken) {
          savePlatformSession(null);
        }
      } else if (resolvedSlug && readSession(resolvedSlug)?.token === usedToken) {
        saveSession(null, resolvedSlug);
      }
    }

    if (
      response.status === 403 &&
      code === "tenant-mismatch" &&
      scope === "tenant" &&
      resolvedSlug
    ) {
      if (!usedToken || readSession(resolvedSlug)?.token === usedToken) {
        saveSession(null, resolvedSlug);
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

export async function listTenants(): Promise<Tenant[]> {
  const response = await api<Envelope<Tenant[]>>("/tenants", {
    scope: "public",
  });
  return response.data;
}

export async function getTenant(slug: string): Promise<Tenant> {
  const response = await api<Envelope<Tenant>>(
    `/tenants/${encodeURIComponent(slug)}`,
    { scope: "public" },
  );
  return response.data;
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
      tenantSlug,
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
      tenantSlug,
    },
  );
}

export function platformLogin(
  email: string,
  password: string,
): Promise<{
  token: string;
  token_type: string;
  expires_in: number;
  user: User;
}> {
  return api<{
    token: string;
    token_type: string;
    expires_in: number;
    user: User;
  }>("/platform/auth/login", {
    method: "POST",
    scope: "platform",
    body: { email, password },
  });
}

export async function listPlatformTenants(): Promise<Tenant[]> {
  const response = await api<Envelope<Tenant[]>>("/platform/tenants", {
    authenticated: true,
    scope: "platform",
  });
  return response.data;
}

export interface CreateTenantPayload {
  slug: string;
  name: string;
  status?: TenantStatus;
  branding?: Partial<TenantBranding>;
}

export async function createPlatformTenant(
  payload: CreateTenantPayload,
): Promise<Tenant> {
  const response = await api<Envelope<Tenant>>("/platform/tenants", {
    method: "POST",
    authenticated: true,
    scope: "platform",
    body: payload,
  });
  return response.data;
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
      scope: "platform",
      body: payload,
    },
  );
  return response.data;
}

export function getPlatformMetricsOverview(): Promise<PlatformMetricsOverview> {
  return api<PlatformMetricsOverview>("/platform/metrics/overview", {
    authenticated: true,
    scope: "platform",
  });
}

export function getPlatformTenantMetrics(
  tenantId: string,
): Promise<TenantMetricsDetail> {
  return api<TenantMetricsDetail>(
    `/platform/tenants/${encodeURIComponent(tenantId)}/metrics`,
    {
      authenticated: true,
      scope: "platform",
    },
  );
}
