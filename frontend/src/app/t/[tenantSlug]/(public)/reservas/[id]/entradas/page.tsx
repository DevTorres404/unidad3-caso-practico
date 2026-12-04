import { CustomerRouteGuard } from "@/components/auth-gate";
import { Tickets } from "@/features/bookings/tickets";

export default function TenantBookingTicketsPage() {
  return (
    <CustomerRouteGuard requireAuth>
      <Tickets />
    </CustomerRouteGuard>
  );
}
