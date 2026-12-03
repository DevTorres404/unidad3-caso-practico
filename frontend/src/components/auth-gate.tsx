"use client";
import { useEffect, type ReactNode } from "react";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { useHydrated, useSession } from "@/lib/hooks";
import { Loading } from "./feedback";
export function AuthGate({
  children,
  admin = false,
}: {
  children: ReactNode;
  admin?: boolean;
}) {
  const ready = useHydrated();
  const session = useSession();
  const router = useRouter();
  const pathname = usePathname();
  useEffect(() => {
    if (ready && !session)
      router.replace(`/ingresar?next=${encodeURIComponent(pathname)}`);
  }, [ready, session, router, pathname]);
  if (!ready || !session) return <Loading text="Comprobando tu sesión…" />;
  if (admin && session.user.role !== "ADMIN")
    return (
      <div className="empty-state">
        <h1>Acceso restringido</h1>
        <p>Esta sección está disponible para administradores.</p>
        <Link href="/">Volver al catálogo</Link>
      </div>
    );
  return children;
}
