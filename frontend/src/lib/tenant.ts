import type { CSSProperties } from "react";
import type { Tenant, TenantSummary } from "./models";

const SLUG_PATTERN = /^[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])$/;
const HEX_COLOR_PATTERN = /^#[0-9a-fA-F]{6}$/;

let activeTenantSlug: string | null = null;
const listeners = new Set<() => void>();

export function normalizeTenantSlug(slug: string | null | undefined): string | null {
  if (!slug) return null;
  const normalized = slug.trim().toLowerCase();
  return SLUG_PATTERN.test(normalized) ? normalized : null;
}

export function extractTenantSlugFromPathname(
  pathname: string | null | undefined,
): string | null {
  if (!pathname) return null;
  const match = pathname.match(/^\/t\/([^/]+)(?:\/|$)/);
  return match ? normalizeTenantSlug(match[1]) : null;
}

export function getActiveTenantSlug(): string | null {
  if (activeTenantSlug) return activeTenantSlug;
  if (typeof window !== "undefined") {
    return extractTenantSlugFromPathname(window.location.pathname);
  }
  return null;
}

export function setActiveTenantSlug(
  slug: string | null,
  options?: { silent?: boolean },
) {
  const normalized = normalizeTenantSlug(slug);
  if (activeTenantSlug === normalized) return;
  activeTenantSlug = normalized;
  if (!options?.silent) {
    listeners.forEach((listener) => listener());
  }
}

export function subscribeActiveTenant(listener: () => void) {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

export function tenantPath(slug: string, subPath = ""): string {
  const clean = subPath.replace(/^\/+/, "");
  return clean ? `/t/${slug}/${clean}` : `/t/${slug}`;
}

export function tenantAccentStyle(
  tenant?: Pick<Tenant | TenantSummary, "branding"> | null,
): CSSProperties | undefined {
  const color =
    tenant?.branding?.accent_color ?? tenant?.branding?.primary_color;
  if (!color || !HEX_COLOR_PATTERN.test(color)) return undefined;
  return {
    "--tenant-accent": color,
  } as CSSProperties;
}

export interface DemoAccountHint {
  label: string;
  role: "USER" | "ADMIN";
  email: string;
  password: string;
}

export function demoAccountsForTenant(slug: string): DemoAccountHint[] {
  if (slug === "luna-live") {
    return [
      {
        label: "Cliente (user1)",
        role: "USER",
        email: "user1@luna-live.test",
        password: "password",
      },
      {
        label: "Cliente (user2)",
        role: "USER",
        email: "user2@luna-live.test",
        password: "password",
      },
      {
        label: "Organizador (admin)",
        role: "ADMIN",
        email: "admin@luna-live.test",
        password: "password",
      },
    ];
  }
  if (slug === "arena-pro") {
    return [
      {
        label: "Cliente (user1)",
        role: "USER",
        email: "user1@arena-pro.test",
        password: "password",
      },
      {
        label: "Cliente (user2)",
        role: "USER",
        email: "user2@arena-pro.test",
        password: "password",
      },
      {
        label: "Organizador (admin)",
        role: "ADMIN",
        email: "admin@arena-pro.test",
        password: "password",
      },
    ];
  }
  return [
    {
      label: "Cliente",
      role: "USER",
      email: `user1@${slug}.test`,
      password: "password",
    },
    {
      label: "Organizador",
      role: "ADMIN",
      email: `admin@${slug}.test`,
      password: "password",
    },
  ];
}
