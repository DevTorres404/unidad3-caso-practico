import { redirect } from "next/navigation";

export default async function LegacyTenantBookingTicketsRedirect({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;
  redirect(`/reservas/${encodeURIComponent(id)}/entradas`);
}
