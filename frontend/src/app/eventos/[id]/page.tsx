import { Suspense } from "react";
import { CustomerRouteGuard } from "@/components/auth-gate";
import { Loading } from "@/components/feedback";
import { PublicShell } from "@/components/public-shell";
import { EventDetail } from "@/features/events/event-detail";

export default function EventDetailPage() {
  return (
    <PublicShell>
      <CustomerRouteGuard>
        <Suspense fallback={<Loading />}>
          <EventDetail />
        </Suspense>
      </CustomerRouteGuard>
    </PublicShell>
  );
}
