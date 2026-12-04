import { CustomerRouteGuard } from "@/components/auth-gate";
import { PublicShell } from "@/components/public-shell";
import { Tickets } from "@/features/bookings/tickets";

export default function BookingTicketsPage() {
  return (
    <PublicShell>
      <CustomerRouteGuard requireAuth>
        <Tickets />
      </CustomerRouteGuard>
    </PublicShell>
  );
}
