import type { ReactNode } from "react";
import { PublicShell } from "@/components/public-shell";

export default function TenantPublicLayout({
  children,
}: {
  children: ReactNode;
}) {
  return <PublicShell>{children}</PublicShell>;
}
