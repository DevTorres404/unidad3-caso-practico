"use client";

import { Building2 } from "lucide-react";
import { useTenant } from "./tenant-provider";

export function TenantSwitcher({ compact = false }: { compact?: boolean }) {
  const { tenantSlug, tenant, tenants, switchTenant } = useTenant();

  if (!tenantSlug) return null;

  const options = tenants.length
    ? tenants
    : tenant
      ? [tenant]
      : [
          {
            id: tenantSlug,
            slug: tenantSlug,
            name: tenantSlug,
            status: "ACTIVE" as const,
          },
        ];

  return (
    <div className={compact ? "tenant-switcher compact" : "tenant-switcher"}>
      <span
        className="tenant-dot"
        style={
          tenant?.branding?.primary_color
            ? { backgroundColor: tenant.branding.primary_color }
            : undefined
        }
        aria-hidden="true"
      />
      <Building2 size={14} aria-hidden="true" />
      <label className="sr-only" htmlFor="tenant-switcher-select">
        Cambiar de organización
      </label>
      <select
        id="tenant-switcher-select"
        aria-label="Cambiar de organización"
        value={tenantSlug}
        onChange={(e) => switchTenant(e.target.value)}
      >
        {options.map((item) => (
          <option key={item.slug} value={item.slug}>
            {item.name}
          </option>
        ))}
      </select>
    </div>
  );
}
