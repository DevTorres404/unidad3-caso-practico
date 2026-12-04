import { Suspense } from "react";
import { Loading } from "@/components/feedback";
import { PublicShell } from "@/components/public-shell";
import { Register } from "@/features/auth/register";

export default function RegisterPage() {
  return (
    <PublicShell>
      <Suspense fallback={<Loading />}>
        <Register />
      </Suspense>
    </PublicShell>
  );
}
