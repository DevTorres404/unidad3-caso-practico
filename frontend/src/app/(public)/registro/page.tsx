import { Suspense } from "react";
import { Register } from "@/features/auth/register";
import { Loading } from "@/components/feedback";
export default function Page() {
  return (
    <Suspense fallback={<Loading />}>
      <Register />
    </Suspense>
  );
}
