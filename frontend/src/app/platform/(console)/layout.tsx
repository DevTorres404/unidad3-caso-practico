import type { ReactNode } from "react";
import { PlatformRouteGuard } from "@/components/auth-gate";
import { PlatformShell } from "@/features/platform/shell";

export default function PlatformConsoleLayout({
  children,
}: {
  children: ReactNode;
}) {
  return (
    <PlatformRouteGuard>
      <PlatformShell>{children}</PlatformShell>
    </PlatformRouteGuard>
  );
}
