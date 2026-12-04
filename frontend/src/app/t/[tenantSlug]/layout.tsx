import type { ReactNode } from "react";
import { TenantProvider } from "@/components/tenant-provider";

export default async function TenantLayout({
  children,
  params,
}: {
  children: ReactNode;
  params: Promise<{ tenantSlug: string }>;
}) {
  const { tenantSlug } = await params;
  return <TenantProvider tenantSlug={tenantSlug}>{children}</TenantProvider>;
}
