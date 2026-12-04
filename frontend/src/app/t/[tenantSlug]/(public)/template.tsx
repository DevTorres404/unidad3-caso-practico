import type { ReactNode } from "react";

export default function TenantPublicTemplate({
  children,
}: {
  children: ReactNode;
}) {
  return <div className="motion-page">{children}</div>;
}
