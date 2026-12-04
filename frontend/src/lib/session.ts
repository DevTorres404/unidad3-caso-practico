import type { Session } from "./models";

export const SESSION_STORAGE_KEY = "butaca.session.v3";
const SESSION_CHANGE_EVENT = "butaca:session-change";

let sessionCache: Session | null | undefined;
const listeners = new Set<() => void>();

function notifyListeners() {
  listeners.forEach((listener) => listener());
  if (typeof window !== "undefined") {
    window.dispatchEvent(new Event(SESSION_CHANGE_EVENT));
  }
}

function isValidSession(saved: unknown): saved is Session {
  if (!saved || typeof saved !== "object") return false;
  const candidate = saved as Partial<Session>;
  const user = candidate.user;
  if (
    typeof candidate.token !== "string" ||
    candidate.token.length === 0 ||
    typeof candidate.expiresAt !== "number" ||
    !Number.isFinite(candidate.expiresAt) ||
    !user ||
    typeof user.id !== "string" ||
    user.id.length === 0 ||
    typeof user.email !== "string" ||
    user.email.length === 0
  ) {
    return false;
  }

  if (user.role === "ADMIN") {
    return (
      typeof user.tenant_id === "string" &&
      user.tenant_id.length > 0 &&
      typeof user.tenant_slug === "string" &&
      user.tenant_slug.length > 0
    );
  }

  if (user.role === "USER" || user.role === "SUPER_ADMIN") {
    return (
      (user.tenant_id === null || user.tenant_id === undefined) &&
      (user.tenant_slug === null || user.tenant_slug === undefined)
    );
  }

  return false;
}

export function readSession(): Session | null {
  if (typeof window === "undefined") return null;

  if (sessionCache === undefined) {
    try {
      const parsed = JSON.parse(
        localStorage.getItem(SESSION_STORAGE_KEY) ?? "null",
      );
      sessionCache = isValidSession(parsed) ? parsed : null;
    } catch {
      sessionCache = null;
    }
  }

  if (sessionCache && sessionCache.expiresAt <= Date.now()) {
    sessionCache = null;
    try {
      localStorage.removeItem(SESSION_STORAGE_KEY);
    } catch {
      /* Memory-only session remains supported. */
    }
  }

  return sessionCache ?? null;
}

export function writeSession(session: Session | null) {
  if (session && !isValidSession(session)) {
    return;
  }

  sessionCache = session;
  if (typeof window !== "undefined") {
    try {
      if (session) {
        localStorage.setItem(SESSION_STORAGE_KEY, JSON.stringify(session));
      } else {
        localStorage.removeItem(SESSION_STORAGE_KEY);
      }
    } catch {
      /* Private browsing may disallow persistence. */
    }
  }

  notifyListeners();
}

export function clearSession() {
  writeSession(null);
}

export function saveSession(session: Session | null) {
  writeSession(session);
}

export function subscribeSession(listener: () => void) {
  listeners.add(listener);
  if (typeof window === "undefined") {
    return () => {
      listeners.delete(listener);
    };
  }

  const onStorage = (event: StorageEvent) => {
    if (!event.key || event.key === SESSION_STORAGE_KEY) {
      sessionCache = undefined;
      listener();
    }
  };

  window.addEventListener("storage", onStorage);
  window.addEventListener(SESSION_CHANGE_EVENT, listener);
  return () => {
    listeners.delete(listener);
    window.removeEventListener("storage", onStorage);
    window.removeEventListener(SESSION_CHANGE_EVENT, listener);
  };
}

export function syncSession(event?: StorageEvent) {
  if (event?.key && event.key !== SESSION_STORAGE_KEY) return;
  sessionCache = undefined;
  listeners.forEach((listener) => listener());
}

export function checkSessionExpiry() {
  const previous = sessionCache;
  readSession();
  if (previous !== sessionCache) {
    notifyListeners();
  }
}
