"use client";
import { useCallback, useEffect, useState, useSyncExternalStore } from "react";
import { api, errorMessage, type ApiScope } from "./api";
import { readSession, subscribeSession } from "./session";

export function useSession() {
  return useSyncExternalStore(subscribeSession, readSession, () => null);
}

const readySubscribe = () => () => {};
export function useHydrated() {
  return useSyncExternalStore(
    readySubscribe,
    () => true,
    () => false,
  );
}

export function useResource<T>(
  path: string | null,
  authenticated = false,
  interval = 0,
  options?: { tenantSlug?: string | null; scope?: ApiScope },
) {
  const session = useSession();
  const scope = options?.scope;
  const resolvedSlug = options?.tenantSlug ?? null;

  const identity = authenticated
    ? (session?.user.id ?? "anonymous")
    : "public";
  const key = `${scope ?? "auto"}:${resolvedSlug ?? "global"}:${identity}:${path}`;
  const [revision, setRevision] = useState(0);
  const [state, setState] = useState<{ key: string; data?: T; error?: string }>(
    { key: "" },
  );

  useEffect(() => {
    if (!path || (authenticated && !session)) return;
    const controller = new AbortController();
    let inFlight = false;
    async function load() {
      if (inFlight) return;
      inFlight = true;
      try {
        const data = await api<T>(path!, {
          authenticated,
          tenantSlug: resolvedSlug,
          scope,
          signal: controller.signal,
        });
        if (!controller.signal.aborted) setState({ key, data });
      } catch (error) {
        if (!controller.signal.aborted)
          setState((previous) => ({
            key,
            data: previous.key === key ? previous.data : undefined,
            error: errorMessage(error),
          }));
      } finally {
        inFlight = false;
      }
    }
    void load();
    const timer = interval
      ? setInterval(() => void load(), interval)
      : undefined;
    return () => {
      controller.abort();
      if (timer) clearInterval(timer);
    };
  }, [path, authenticated, interval, revision, key, session, resolvedSlug, scope]);

  const refresh = useCallback(() => setRevision((value) => value + 1), []);
  const visible = state.key === key ? state : undefined;
  return {
    data: visible?.data,
    error: visible?.error,
    loading: Boolean(path) && !visible,
    refresh,
  };
}
