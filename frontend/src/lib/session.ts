import type { Session } from "./models";

const KEY = "butaca.session.v1";
let current: Session | null | undefined;
const listeners = new Set<() => void>();
function notify() {
  listeners.forEach((listener) => listener());
}
export function readSession(): Session | null {
  if (typeof window === "undefined") return null;
  if (current === undefined) {
    try {
      const saved = JSON.parse(localStorage.getItem(KEY) ?? "null");
      current =
        saved &&
        typeof saved.token === "string" &&
        typeof saved.expiresAt === "number" &&
        typeof saved.user?.id === "string" &&
        typeof saved.user?.email === "string" &&
        ["USER", "ADMIN"].includes(saved.user?.role)
          ? saved
          : null;
    } catch {
      current = null;
    }
  }
  if (current && current.expiresAt <= Date.now()) {
    current = null;
    try {
      localStorage.removeItem(KEY);
    } catch {
      /* Memory-only session remains supported. */
    }
  }
  return current ?? null;
}
export function saveSession(session: Session | null) {
  current = session;
  try {
    if (session) localStorage.setItem(KEY, JSON.stringify(session));
    else localStorage.removeItem(KEY);
  } catch {
    /* Private browsing may disallow persistence. */
  }
  notify();
}
export function subscribeSession(listener: () => void) {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}
export function syncSession(event?: StorageEvent) {
  if (event?.key && event.key !== KEY) return;
  current = undefined;
  notify();
}
export function checkSessionExpiry() {
  const previous = current;
  readSession();
  if (previous !== current) notify();
}
