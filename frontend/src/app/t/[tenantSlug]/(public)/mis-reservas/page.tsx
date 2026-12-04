import { redirect } from "next/navigation";

export default function LegacyTenantMyBookingsRedirect() {
  redirect("/mis-reservas");
}
