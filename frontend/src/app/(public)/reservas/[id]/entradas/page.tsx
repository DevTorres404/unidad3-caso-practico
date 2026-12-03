import { AuthGate } from "@/components/auth-gate";
import { Tickets } from "@/features/bookings/tickets";
export default function Page() {
  return (
    <AuthGate>
      <Tickets />
    </AuthGate>
  );
}
