import { CustomerRouteGuard } from "@/components/auth-gate";
import { BookingHistory } from "@/features/bookings/history";

export default function TenantMyBookingsPage() {
  return (
    <CustomerRouteGuard requireAuth>
      <BookingHistory />
    </CustomerRouteGuard>
  );
}
