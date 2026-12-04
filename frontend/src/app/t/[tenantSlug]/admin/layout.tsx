import type { ReactNode } from "react";
import { AdminRouteGuard } from "@/components/auth-gate";
import { AdminShell } from "@/features/admin/shell";

export default function TenantAdminLayout({
  children,
}: {
  children: ReactNode;
}) {
  return (
    <AdminRouteGuard>
      <AdminShell>{children}</AdminShell>
    </AdminRouteGuard>
  );
}
