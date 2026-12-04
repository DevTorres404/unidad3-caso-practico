import { Suspense } from "react";
import { CustomerRouteGuard } from "@/components/auth-gate";
import { Loading } from "@/components/feedback";
import { PublicShell } from "@/components/public-shell";
import { Catalog } from "@/features/events/catalog";

export default function EventsCatalogPage() {
  return (
    <PublicShell>
      <CustomerRouteGuard>
        <Suspense fallback={<Loading />}>
          <Catalog />
        </Suspense>
      </CustomerRouteGuard>
    </PublicShell>
  );
}
