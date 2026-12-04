import { redirect } from "next/navigation";

export default function LegacyTenantBookingsRedirect() {
  redirect("/mis-reservas");
}
