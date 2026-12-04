import type { ReactNode } from "react";

export default function PlatformConsoleTemplate({
  children,
}: {
  children: ReactNode;
}) {
  return <div className="motion-page">{children}</div>;
}
