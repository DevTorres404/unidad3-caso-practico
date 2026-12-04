import { redirect } from "next/navigation";

export default async function LegacyTenantEventDetailRedirect({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;
  redirect(`/eventos/${encodeURIComponent(id)}`);
}
