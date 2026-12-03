import { AuthGate } from "@/components/auth-gate";
import { Checkout } from "@/features/bookings/checkout";
export default function Page() {
  return (
    <AuthGate>
      <Checkout />
    </AuthGate>
  );
}
