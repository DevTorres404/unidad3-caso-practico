import { AuthGate } from "@/components/auth-gate";
import { AdminShell } from "@/features/admin/shell";
export default function Layout({ children }: { children: React.ReactNode }) {
  return (
    <AuthGate admin>
      <AdminShell>{children}</AdminShell>
    </AuthGate>
  );
}
