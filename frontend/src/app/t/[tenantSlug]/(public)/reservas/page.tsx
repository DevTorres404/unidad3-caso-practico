import { CustomerRouteGuard } from "@/components/auth-gate";
import { BookingHistory } from "@/features/bookings/history";

export default function TenantBookingsPage() {
  return (
    <CustomerRouteGuard requireAuth>
      <BookingHistory />
    </CustomerRouteGuard>
  );
}
