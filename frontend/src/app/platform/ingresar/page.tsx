import { Suspense } from "react";
import { Loading } from "@/components/feedback";
import { PlatformLogin } from "@/features/platform/login";

export default function PlatformLoginPage() {
  return (
    <Suspense fallback={<Loading />}>
      <PlatformLogin />
    </Suspense>
  );
}
