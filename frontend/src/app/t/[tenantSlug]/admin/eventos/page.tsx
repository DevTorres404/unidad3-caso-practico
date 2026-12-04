import { redirect } from "next/navigation";

export default function LegacyTenantAdminEventsRedirect() {
  redirect("/admin/eventos");
}
