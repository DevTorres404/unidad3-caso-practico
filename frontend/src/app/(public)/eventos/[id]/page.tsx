import { Suspense } from "react";
import { EventDetail } from "@/features/events/event-detail";
import { Loading } from "@/components/feedback";
export default function Page() {
  return (
    <Suspense fallback={<Loading />}>
      <EventDetail />
    </Suspense>
  );
}
