import { Suspense } from "react";
import { Loading } from "@/components/feedback";
import { Login } from "@/features/auth/login";

export default function TenantLoginPage() {
  return (
    <Suspense fallback={<Loading />}>
      <Login />
    </Suspense>
  );
}
