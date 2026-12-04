import { Suspense } from "react";
import { Loading } from "@/components/feedback";
import { Register } from "@/features/auth/register";

export default function TenantRegisterPage() {
  return (
    <Suspense fallback={<Loading />}>
      <Register />
    </Suspense>
  );
}
