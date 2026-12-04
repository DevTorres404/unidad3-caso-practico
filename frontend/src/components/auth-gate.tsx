"use client";
import { useEffect, type ReactNode } from "react";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { useHydrated, usePlatformSession, useSession } from "@/lib/hooks";
import { tenantPath } from "@/lib/tenant";
import { useTenant } from "./tenant-provider";
import { Loading } from "./feedback";

export function CustomerRouteGuard({
  children,
  requireAuth = false,
}: {
  children: ReactNode;
  requireAuth?: boolean;
}) {
  const ready = useHydrated();
  const { tenantSlug } = useTenant();
  const session = useSession(tenantSlug);
  const platformSession = usePlatformSession();
  const router = useRouter();
  const pathname = usePathname();

  const isSuperAdmin =
    ready && platformSession?.user.role === "SUPER_ADMIN" && !session;
  const isTenantAdmin = ready && session?.user.role === "ADMIN";
  const missingAuth = ready && requireAuth && !session;

  useEffect(() => {
    if (!ready) return;
    if (isSuperAdmin) {
      router.replace("/platform");
      return;
    }
    if (isTenantAdmin && tenantSlug) {
      router.replace(tenantPath(tenantSlug, "admin"));
      return;
    }
    if (missingAuth) {
      const loginTarget = tenantSlug
        ? tenantPath(tenantSlug, "ingresar")
        : "/ingresar";
      router.replace(`${loginTarget}?next=${encodeURIComponent(pathname)}`);
    }
  }, [
    ready,
    isSuperAdmin,
    isTenantAdmin,
    missingAuth,
    tenantSlug,
    router,
    pathname,
  ]);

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
  const { tenantSlug } = useTenant();
  const session = useSession(tenantSlug);
  const platformSession = usePlatformSession();
  const router = useRouter();
  const pathname = usePathname();

  const isSuperAdmin =
    ready && platformSession?.user.role === "SUPER_ADMIN" && !session;
  const wrongRole =
    ready &&
    Boolean(session) &&
    (session!.user.role !== "ADMIN" ||
      (Boolean(tenantSlug) && session!.user.tenant_slug !== tenantSlug));

  useEffect(() => {
    if (!ready) return;
    if (isSuperAdmin) {
      router.replace("/platform");
      return;
    }
    if (!session) {
      const loginTarget = tenantSlug
        ? tenantPath(tenantSlug, "ingresar")
        : "/ingresar";
      router.replace(`${loginTarget}?next=${encodeURIComponent(pathname)}`);
      return;
    }
    if (wrongRole) {
      router.replace(tenantSlug ? tenantPath(tenantSlug, "eventos") : "/");
    }
  }, [ready, isSuperAdmin, session, wrongRole, tenantSlug, router, pathname]);

  if (!ready || !session) {
    return <Loading text="Comprobando tu sesión…" />;
  }
  if (isSuperAdmin) {
    return <Loading text="Redirigiendo a la consola de plataforma…" />;
  }
  if (wrongRole) {
    return (
      <div className="empty-state">
        <h1>Acceso restringido</h1>
        <p>Esta sección está disponible únicamente para administradores.</p>
        <Link href={tenantSlug ? tenantPath(tenantSlug, "eventos") : "/"}>
          Volver al catálogo
        </Link>
      </div>
    );
  }
  return children;
}

export function PlatformRouteGuard({ children }: { children: ReactNode }) {
  const ready = useHydrated();
  const platformSession = usePlatformSession();
  const router = useRouter();
  const pathname = usePathname();

  const authorized = ready && platformSession?.user.role === "SUPER_ADMIN";

  useEffect(() => {
    if (!ready) return;
    if (!authorized) {
      router.replace(
        `/platform/ingresar?next=${encodeURIComponent(pathname)}`,
      );
    }
  }, [ready, authorized, router, pathname]);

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
