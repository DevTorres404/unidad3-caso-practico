"use client";
import { useCallback, useEffect, useState, useSyncExternalStore } from "react";
import { api, errorMessage, type ApiScope } from "./api";
import {
  readPlatformSession,
  readSession,
  subscribePlatformSession,
  subscribeSession,
} from "./session";
import { getActiveTenantSlug, subscribeActiveTenant } from "./tenant";

export function useActiveTenantSlug() {
  return useSyncExternalStore(
    subscribeActiveTenant,
    getActiveTenantSlug,
    () => null,
  );
}

export function useSession(tenantSlug?: string | null) {
  const activeSlug = useActiveTenantSlug();
  const resolvedSlug = tenantSlug ?? activeSlug;
  return useSyncExternalStore(
    subscribeSession,
    () => readSession(resolvedSlug),
    () => null,
  );
}

export function usePlatformSession() {
  return useSyncExternalStore(
    subscribePlatformSession,
    readPlatformSession,
    () => null,
  );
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
  const activeSlug = useActiveTenantSlug();
  const scope = options?.scope;
  const resolvedSlug =
    scope === "platform" || scope === "public"
      ? null
      : (options?.tenantSlug ?? activeSlug);
  const tenantSession = useSession(resolvedSlug);
  const platformSession = usePlatformSession();
  const session = scope === "platform" ? platformSession : tenantSession;

  const identity = authenticated
    ? (session?.user.id ?? "anonymous")
    : "public";
  const key = `${scope ?? "auto"}:${resolvedSlug ?? "none"}:${identity}:${path}`;
  const [revision, setRevision] = useState(0);
  const [state, setState] = useState<{ key: string; data?: T; error?: string }>(
    { key: "" },
  );

  useEffect(() => {
    if (!path || (authenticated && !session)) return;
    if (scope !== "platform" && scope !== "public" && !path.startsWith("/tenants") && !path.startsWith("/platform") && !resolvedSlug) {
      return;
    }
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
