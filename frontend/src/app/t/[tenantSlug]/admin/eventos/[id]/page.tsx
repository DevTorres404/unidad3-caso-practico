import { redirect } from "next/navigation";

export default async function LegacyTenantAdminEventDetailRedirect({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;
  redirect(`/admin/eventos/${encodeURIComponent(id)}`);
}
