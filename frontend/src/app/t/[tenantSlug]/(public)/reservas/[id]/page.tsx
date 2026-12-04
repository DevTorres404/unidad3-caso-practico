import { CustomerRouteGuard } from "@/components/auth-gate";
import { Checkout } from "@/features/bookings/checkout";

export default function TenantBookingCheckoutPage() {
  return (
    <CustomerRouteGuard requireAuth>
      <Checkout />
    </CustomerRouteGuard>
  );
}
