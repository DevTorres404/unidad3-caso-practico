import { intentFor, type Intent } from "./rules";
const fallback = new Map<string, string>();
export const intentStorage = {
  getItem(key: string) {
    try {
      return sessionStorage.getItem(key) ?? fallback.get(key) ?? null;
    } catch {
      return fallback.get(key) ?? null;
    }
  },
  setItem(key: string, value: string) {
    try {
      sessionStorage.setItem(key, value);
      fallback.delete(key);
    } catch {
      fallback.set(key, value);
    }
  },
  removeItem(key: string) {
    fallback.delete(key);
    try {
      sessionStorage.removeItem(key);
    } catch {
      /* Memory-only mode. */
    }
  },
};
export function bookingIntent(
  userId: string,
  eventId: string,
  seatIds: string[],
) {
  return intentFor(
    `butaca.booking:${userId}:${eventId}`,
    { event_id: eventId, seat_ids: [...seatIds].sort() },
    intentStorage,
  );
}
export function readIntent<T>(scope: string): Intent<T> | null {
  try {
    const value = JSON.parse(intentStorage.getItem(scope) ?? "null");
    return typeof value?.key === "string" && value?.payload ? value : null;
  } catch {
    return null;
  }
}
