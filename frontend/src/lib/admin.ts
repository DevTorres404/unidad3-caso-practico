"use client";
import { useSyncExternalStore } from "react";
const listeners = new Set<() => void>();
const memory = new Map<string, string>();
const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
function raw(userId: string) {
  try {
    return (
      localStorage.getItem(`butaca.managed:${userId}`) ??
      memory.get(userId) ??
      "[]"
    );
  } catch {
    return memory.get(userId) ?? "[]";
  }
}
function parse(value: string): string[] {
  try {
    const values = JSON.parse(value);
    return Array.isArray(values)
      ? values.filter(
          (item): item is string => typeof item === "string" && uuid.test(item),
        )
      : [];
  } catch {
    return [];
  }
}
export function rememberManagedEvent(userId: string, eventId: string) {
  const value = JSON.stringify(
    [...new Set([eventId, ...parse(raw(userId))])].slice(0, 100),
  );
  memory.set(userId, value);
  try {
    localStorage.setItem(`butaca.managed:${userId}`, value);
  } catch {
    /* Keep the event reachable in this session. */
  }
  listeners.forEach((listener) => listener());
}
function subscribe(listener: () => void) {
  listeners.add(listener);
  window.addEventListener("storage", listener);
  return () => {
    listeners.delete(listener);
    window.removeEventListener("storage", listener);
  };
}
export function useManagedEvents(userId: string) {
  const value = useSyncExternalStore(
    subscribe,
    () => raw(userId),
    () => "[]",
  );
  return parse(value);
}
export function toLocalInput(value: string) {
  return new Date(Date.parse(value) - 5 * 3600000).toISOString().slice(0, 16);
}
export function toUtc(value: string) {
  return new Date(`${value}:00-05:00`).toISOString();
}
export function priceToCents(value: string) {
  const normalized = value.trim().replace(",", ".");
  if (!/^\d+(\.\d{1,2})?$/.test(normalized)) return null;
  const [whole, fraction = ""] = normalized.split(".");
  const cents = Number(whole) * 100 + Number(fraction.padEnd(2, "0"));
  return Number.isSafeInteger(cents) && cents > 0 && cents <= 2147483647
    ? cents
    : null;
}
