import { redirect } from "next/navigation";

export default async function LegacyTenantHomeRedirect({
  params,
}: {
  params: Promise<{ tenantSlug: string }>;
}) {
  const { tenantSlug } = await params;
  redirect(`/?tenant=${encodeURIComponent(tenantSlug)}`);
}
