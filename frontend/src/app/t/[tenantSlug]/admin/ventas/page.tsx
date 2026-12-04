import { redirect } from "next/navigation";

export default function LegacyTenantAdminSalesRedirect() {
  redirect("/admin/ventas");
}
