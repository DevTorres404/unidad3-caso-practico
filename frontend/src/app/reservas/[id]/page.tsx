import { CustomerRouteGuard } from "@/components/auth-gate";
import { PublicShell } from "@/components/public-shell";
import { Checkout } from "@/features/bookings/checkout";

export default function BookingCheckoutPage() {
  return (
    <PublicShell>
      <CustomerRouteGuard requireAuth>
        <Checkout />
      </CustomerRouteGuard>
    </PublicShell>
  );
}
