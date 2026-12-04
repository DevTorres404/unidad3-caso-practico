import { CustomerRouteGuard } from "@/components/auth-gate";
import { Catalog } from "@/features/events/catalog";

export default function TenantHomePage() {
  return (
    <CustomerRouteGuard>
      <Catalog />
    </CustomerRouteGuard>
  );
}
