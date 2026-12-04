import { Suspense } from "react";
import { CustomerRouteGuard } from "@/components/auth-gate";
import { Loading } from "@/components/feedback";
import { EventDetail } from "@/features/events/event-detail";

export default function TenantEventDetailPage() {
  return (
    <CustomerRouteGuard>
      <Suspense fallback={<Loading />}>
        <EventDetail />
      </Suspense>
    </CustomerRouteGuard>
  );
}
