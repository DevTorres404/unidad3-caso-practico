import { AuthGate } from "@/components/auth-gate";
import { BookingHistory } from "@/features/bookings/history";
export default function Page() {
  return (
    <AuthGate>
      <BookingHistory />
    </AuthGate>
  );
}
