import { redirect } from "next/navigation";

export default function LegacyTenantAdminNewEventRedirect() {
  redirect("/admin/eventos/nuevo");
}
