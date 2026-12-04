"use client";
import { useEffect, type ReactNode } from "react";
import { usePathname, useRouter } from "next/navigation";
import { useHydrated, useSession } from "@/lib/hooks";
import { Loading } from "./feedback";

export function CustomerRouteGuard({
  children,
  requireAuth = false,
}: {
  children: ReactNode;
  requireAuth?: boolean;
}) {
  const ready = useHydrated();
  const session = useSession();
  const router = useRouter();
  const pathname = usePathname();

  const isSuperAdmin = ready && session?.user.role === "SUPER_ADMIN";
  const isTenantAdmin = ready && session?.user.role === "ADMIN";
  const missingAuth = ready && requireAuth && !session;

  useEffect(() => {
    if (!ready) return;
    if (isSuperAdmin) {
      router.replace("/platform");
      return;
    }
    if (isTenantAdmin) {
      router.replace("/admin");
      return;
    }
    if (missingAuth) {
      router.replace(`/ingresar?next=${encodeURIComponent(pathname)}`);
    }
  }, [ready, isSuperAdmin, isTenantAdmin, missingAuth, router, pathname]);

  if (requireAuth && (!ready || !session)) {
    return <Loading text="Comprobando tu sesión…" />;
  }
  if (isSuperAdmin) {
    return <Loading text="Redirigiendo a la consola de plataforma…" />;
  }
  if (isTenantAdmin) {
    return <Loading text="Redirigiendo al panel de administración…" />;
  }

  return children;
}

export function AdminRouteGuard({ children }: { children: ReactNode }) {
  const ready = useHydrated();
  const session = useSession();
  const router = useRouter();
  const pathname = usePathname();

  const isSuperAdmin = ready && session?.user.role === "SUPER_ADMIN";
  const isCustomer = ready && session?.user.role === "USER";
  const authorized = ready && session?.user.role === "ADMIN";

  useEffect(() => {
    if (!ready) return;
    if (isSuperAdmin) {
      router.replace("/platform");
      return;
    }
    if (!session) {
      router.replace(`/ingresar?next=${encodeURIComponent(pathname)}`);
      return;
    }
    if (isCustomer) {
      router.replace("/");
    }
  }, [ready, isSuperAdmin, isCustomer, session, router, pathname]);

  if (!ready || !session) {
    return <Loading text="Comprobando tu sesión…" />;
  }
  if (isSuperAdmin) {
    return <Loading text="Redirigiendo a la consola de plataforma…" />;
  }
  if (!authorized) {
    return <Loading text="Redirigiendo al catálogo…" />;
  }
  return children;
}

export function PlatformRouteGuard({ children }: { children: ReactNode }) {
  const ready = useHydrated();
  const session = useSession();
  const router = useRouter();
  const pathname = usePathname();

  const isTenantAdmin = ready && session?.user.role === "ADMIN";
  const isCustomer = ready && session?.user.role === "USER";
  const authorized = ready && session?.user.role === "SUPER_ADMIN";

  useEffect(() => {
    if (!ready) return;
    if (!session) {
      router.replace(`/ingresar?next=${encodeURIComponent(pathname)}`);
      return;
    }
    if (isTenantAdmin) {
      router.replace("/admin");
      return;
    }
    if (isCustomer) {
      router.replace("/");
    }
  }, [ready, session, isTenantAdmin, isCustomer, router, pathname]);

  if (!authorized) {
    return <Loading text="Comprobando sesión de plataforma…" />;
  }
  return children;
}

export function AuthGate({
  children,
  admin = false,
}: {
  children: ReactNode;
  admin?: boolean;
}) {
  if (admin) {
    return <AdminRouteGuard>{children}</AdminRouteGuard>;
  }
  return <CustomerRouteGuard requireAuth>{children}</CustomerRouteGuard>;
}
