import type { Problem } from "./models";
import { readSession, saveSession } from "./session";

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
interface ApiOptions extends Omit<RequestInit, "body"> {
  body?: unknown;
  authenticated?: boolean;
  idempotencyKey?: string;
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
export async function api<T>(
  path: string,
  { body, authenticated = false, idempotencyKey, ...options }: ApiOptions = {},
): Promise<T> {
  if (
    !path.startsWith("/") ||
    path.startsWith("//") ||
    path.includes("..") ||
    path.includes("://")
  )
    throw new Error("Ruta API inválida");
  const headers = new Headers(options.headers);
  headers.set("Accept", "application/json");
  headers.set("X-Correlation-Id", crypto.randomUUID());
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
      : await response.json().catch(() => undefined);
  if (!response.ok) {
    if (
      response.status === 401 &&
      authenticated &&
      readSession()?.token === usedToken
    )
      saveSession(null);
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
    throw new ApiError(
      response.status,
      messages[response.status] ?? "No se pudo completar la operación.",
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
