import { redirect } from "next/navigation";

export default function LegacyTenantLoginRedirect() {
  redirect("/ingresar");
}
