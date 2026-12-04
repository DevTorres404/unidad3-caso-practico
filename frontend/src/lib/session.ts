import type { Session } from "./models";
import { getActiveTenantSlug, normalizeTenantSlug } from "./tenant";

const TENANT_KEY_PREFIX = "butaca.session.v2.";
const PLATFORM_KEY = "butaca.platform.session.v2";

const tenantCache = new Map<string, Session | null | undefined>();
let platformCache: Session | null | undefined;

const tenantListeners = new Set<() => void>();
const platformListeners = new Set<() => void>();

function notifyTenantListeners() {
  tenantListeners.forEach((listener) => listener());
}

function notifyPlatformListeners() {
  platformListeners.forEach((listener) => listener());
}

export function tenantSessionStorageKey(tenantSlug: string): string {
  return `${TENANT_KEY_PREFIX}${tenantSlug}`;
}

export function platformSessionStorageKey(): string {
  return PLATFORM_KEY;
}

function isValidTenantSession(
  saved: unknown,
  expectedSlug: string,
): saved is Session {
  if (!saved || typeof saved !== "object") return false;
  const candidate = saved as Partial<Session>;
  return (
    typeof candidate.token === "string" &&
    candidate.token.length > 0 &&
    typeof candidate.expiresAt === "number" &&
    typeof candidate.user?.id === "string" &&
    typeof candidate.user?.email === "string" &&
    (candidate.user?.role === "USER" || candidate.user?.role === "ADMIN") &&
    candidate.user?.tenant_slug === expectedSlug
  );
}

function isValidPlatformSession(saved: unknown): saved is Session {
  if (!saved || typeof saved !== "object") return false;
  const candidate = saved as Partial<Session>;
  return (
    typeof candidate.token === "string" &&
    candidate.token.length > 0 &&
    typeof candidate.expiresAt === "number" &&
    typeof candidate.user?.id === "string" &&
    typeof candidate.user?.email === "string" &&
    candidate.user?.role === "SUPER_ADMIN"
  );
}

function resolveSlug(tenantSlug?: string | null): string | null {
  return normalizeTenantSlug(tenantSlug) ?? getActiveTenantSlug();
}

export function readSession(tenantSlug?: string | null): Session | null {
  if (typeof window === "undefined") return null;
  const slug = resolveSlug(tenantSlug);
  if (!slug) return null;

  let current = tenantCache.get(slug);
  if (current === undefined) {
    try {
      const parsed = JSON.parse(
        localStorage.getItem(tenantSessionStorageKey(slug)) ?? "null",
      );
      current = isValidTenantSession(parsed, slug) ? parsed : null;
    } catch {
      current = null;
    }
    tenantCache.set(slug, current);
  }

  if (current && current.expiresAt <= Date.now()) {
    current = null;
    tenantCache.set(slug, null);
    try {
      localStorage.removeItem(tenantSessionStorageKey(slug));
    } catch {
      /* Memory-only session remains supported. */
    }
  }

  return current ?? null;
}

export function saveSession(
  session: Session | null,
  tenantSlug?: string | null,
) {
  const slug =
    normalizeTenantSlug(tenantSlug) ??
    normalizeTenantSlug(session?.user.tenant_slug) ??
    getActiveTenantSlug();

  if (!slug) {
    if (!session) {
      tenantCache.clear();
      notifyTenantListeners();
    }
    return;
  }

  if (session && !isValidTenantSession(session, slug)) {
    return;
  }

  tenantCache.set(slug, session);
  try {
    const key = tenantSessionStorageKey(slug);
    if (session) localStorage.setItem(key, JSON.stringify(session));
    else localStorage.removeItem(key);
  } catch {
    /* Private browsing may disallow persistence. */
  }
  notifyTenantListeners();
}

export function subscribeSession(listener: () => void) {
  tenantListeners.add(listener);
  return () => {
    tenantListeners.delete(listener);
  };
}

export function syncSession(event?: StorageEvent) {
  if (event?.key) {
    if (event.key === PLATFORM_KEY) {
      syncPlatformSession(event);
      return;
    }
    if (!event.key.startsWith(TENANT_KEY_PREFIX)) return;
    const slug = event.key.slice(TENANT_KEY_PREFIX.length);
    tenantCache.delete(slug);
  } else {
    tenantCache.clear();
  }
  notifyTenantListeners();
}

export function readPlatformSession(): Session | null {
  if (typeof window === "undefined") return null;
  if (platformCache === undefined) {
    try {
      const parsed = JSON.parse(localStorage.getItem(PLATFORM_KEY) ?? "null");
      platformCache = isValidPlatformSession(parsed) ? parsed : null;
    } catch {
      platformCache = null;
    }
  }
  if (platformCache && platformCache.expiresAt <= Date.now()) {
    platformCache = null;
    try {
      localStorage.removeItem(PLATFORM_KEY);
    } catch {
      /* Memory-only session remains supported. */
    }
  }
  return platformCache ?? null;
}

export function savePlatformSession(session: Session | null) {
  if (session && !isValidPlatformSession(session)) {
    return;
  }
  platformCache = session;
  try {
    if (session) localStorage.setItem(PLATFORM_KEY, JSON.stringify(session));
    else localStorage.removeItem(PLATFORM_KEY);
  } catch {
    /* Private browsing may disallow persistence. */
  }
  notifyPlatformListeners();
}

export function subscribePlatformSession(listener: () => void) {
  platformListeners.add(listener);
  return () => {
    platformListeners.delete(listener);
  };
}

export function syncPlatformSession(event?: StorageEvent) {
  if (event?.key && event.key !== PLATFORM_KEY) return;
  platformCache = undefined;
  notifyPlatformListeners();
}

export function checkSessionExpiry() {
  const activeSlug = getActiveTenantSlug();
  if (activeSlug) {
    const previous = tenantCache.get(activeSlug);
    readSession(activeSlug);
    if (previous !== tenantCache.get(activeSlug)) {
      notifyTenantListeners();
    }
  }

  const prevPlatform = platformCache;
  readPlatformSession();
  if (prevPlatform !== platformCache) {
    notifyPlatformListeners();
  }
}
