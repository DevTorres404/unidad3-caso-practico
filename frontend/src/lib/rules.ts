import type {
  Seat,
  BookingStatus,
  EventStatus,
  TenantStatus,
  UserRole,
} from "./models";

export const MAX_SEATS = 10;

export const categories = {
  CONCERT: "Conciertos",
  SPORTS: "Deportes",
  SHOW: "Espectáculos",
} as const;

export const statusLabels: Record<
  BookingStatus | EventStatus | TenantStatus | "APPROVED" | "REJECTED" | "ISSUED" | "VOIDED",
  string
> = {
  PENDING: "Pendiente",
  CONFIRMED: "Confirmada",
  CANCELLED: "Cancelada",
  EXPIRED: "Expirada",
  DRAFT: "Borrador",
  PUBLISHED: "Publicado",
  COMPLETED: "Finalizado",
  ACTIVE: "Activo",
  SUSPENDED: "Suspendido",
  APPROVED: "Aprobado",
  REJECTED: "Rechazado",
  ISSUED: "Emitido",
  VOIDED: "Anulado",
};

export function formatCurrencyCents(cents: number, currency = "USD") {
  try {
    return new Intl.NumberFormat("es-EC", {
      style: "currency",
      currency,
    }).format(cents / 100);
  } catch {
    return `${currency} ${(cents / 100).toFixed(2)}`;
  }
}

export function money(cents: number) {
  return formatCurrencyCents(cents, "USD");
}

export function dateTime(date: string) {
  return new Intl.DateTimeFormat("es-EC", {
    dateStyle: "medium",
    timeStyle: "short",
    timeZone: "America/Guayaquil",
  }).format(new Date(date));
}

export function eligible(seat: Seat) {
  return seat.status === "AVAILABLE" && !seat.event_cancelled;
}

export function reconcileSelection(ids: string[], seats: Seat[]) {
  const allowed = new Set(seats.filter(eligible).map((seat) => seat.id));
  return [...new Set(ids)].filter((id) => allowed.has(id)).slice(0, MAX_SEATS);
}

export function selectionTotal(ids: string[], seats: Seat[]) {
  const selected = new Set(ids);
  return seats
    .filter((seat) => selected.has(seat.id) && eligible(seat))
    .reduce((sum, seat) => sum + seat.price_cents, 0);
}

export function secondsRemaining(expiresAt: string, now = Date.now()) {
  const time = Date.parse(expiresAt);
  return Number.isFinite(time)
    ? Math.max(0, Math.ceil((time - now) / 1000))
    : 0;
}

export function formatCountdown(seconds: number) {
  return `${Math.floor(seconds / 60)
    .toString()
    .padStart(2, "0")}:${(seconds % 60).toString().padStart(2, "0")}`;
}

export function safeReturnPath(
  path: string | null,
  role?: UserRole,
  tenantSlug?: string | null,
) {
  const isCleanInternal =
    Boolean(path) &&
    path!.startsWith("/") &&
    !path!.startsWith("//") &&
    !/[\\\u0000-\u001f]/.test(path!) &&
    !path!.startsWith("/ingresar") &&
    !path!.startsWith("/registro") &&
    !path!.startsWith("/platform/ingresar");

  if (role === "SUPER_ADMIN") {
    if (
      isCleanInternal &&
      (path === "/platform" || path!.startsWith("/platform/"))
    ) {
      return path!;
    }
    return "/platform";
  }

  if (tenantSlug) {
    const prefix = `/t/${tenantSlug}`;
    const adminBase = `${prefix}/admin`;
    const userDefault = `${prefix}/eventos`;
    const authLogin = `${prefix}/ingresar`;
    const authRegister = `${prefix}/registro`;

    if (
      !isCleanInternal ||
      path!.startsWith(authLogin) ||
      path!.startsWith(authRegister) ||
      path!.startsWith("/platform")
    ) {
      return role === "ADMIN" ? adminBase : userDefault;
    }

    if (role === "ADMIN") {
      return path === adminBase || path!.startsWith(`${adminBase}/`)
        ? path!
        : adminBase;
    }

    if (
      path === adminBase ||
      path!.startsWith(`${adminBase}/`) ||
      path === "/admin" ||
      path!.startsWith("/admin/")
    ) {
      return userDefault;
    }

    if (path === prefix || path!.startsWith(`${prefix}/`)) {
      return path!;
    }
    return userDefault;
  }

  if (!isCleanInternal) return role === "ADMIN" ? "/admin" : "/mis-reservas";
  if (
    role &&
    role !== "ADMIN" &&
    (path === "/admin" || path!.startsWith("/admin/"))
  ) {
    return "/mis-reservas";
  }
  return path!;
}

export function canonical(value: unknown): string {
  if (Array.isArray(value)) return `[${value.map(canonical).join(",")}]`;
  if (value && typeof value === "object")
    return `{${Object.entries(value)
      .sort(([a], [b]) => a.localeCompare(b))
      .map(([key, val]) => `${JSON.stringify(key)}:${canonical(val)}`)
      .join(",")}}`;
  return JSON.stringify(value) ?? "null";
}

export interface Intent<T = unknown> {
  key: string;
  fingerprint: string;
  payload: T;
}

export function intentFor<T>(
  scope: string,
  payload: T,
  storage: Pick<Storage, "getItem" | "setItem">,
): Intent<T> {
  const fingerprint = canonical(payload);
  let previous: Intent<T> | null = null;
  try {
    previous = JSON.parse(storage.getItem(scope) ?? "null");
  } catch {
    /* Replace corrupted state. */
  }
  if (previous?.key && previous.fingerprint === fingerprint) return previous;
  const intent = { key: crypto.randomUUID(), fingerprint, payload };
  storage.setItem(scope, JSON.stringify(intent));
  return intent;
}

export function canEditStructure(status: EventStatus) {
  return status === "DRAFT";
}

export function nextEventStates(status: EventStatus): EventStatus[] {
  return status === "DRAFT"
    ? ["DRAFT", "PUBLISHED", "CANCELLED"]
    : status === "PUBLISHED"
      ? ["PUBLISHED", "CANCELLED", "COMPLETED"]
      : [status];
}
