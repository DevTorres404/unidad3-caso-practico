import { CustomerRouteGuard } from "@/components/auth-gate";
import { Catalog } from "@/features/events/catalog";

export default function TenantEventsPage() {
  return (
    <CustomerRouteGuard>
      <Catalog />
    </CustomerRouteGuard>
  );
}
