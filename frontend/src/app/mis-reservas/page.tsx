import { CustomerRouteGuard } from "@/components/auth-gate";
import { PublicShell } from "@/components/public-shell";
import { BookingHistory } from "@/features/bookings/history";

export default function MyBookingsPage() {
  return (
    <PublicShell>
      <CustomerRouteGuard requireAuth>
        <BookingHistory />
      </CustomerRouteGuard>
    </PublicShell>
  );
}
