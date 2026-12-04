import { Suspense } from "react";
import { Loading } from "@/components/feedback";
import { PublicShell } from "@/components/public-shell";
import { Login } from "@/features/auth/login";

export default function LoginPage() {
  return (
    <PublicShell>
      <Suspense fallback={<Loading />}>
        <Login />
      </Suspense>
    </PublicShell>
  );
}
