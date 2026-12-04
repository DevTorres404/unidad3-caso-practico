import { redirect } from "next/navigation";

export default function LegacyTenantAdminRedirect() {
  redirect("/admin");
}
