"use client";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { LogOut, UserRound, ShieldCheck, ArrowLeftRight } from "lucide-react";
import { useSession } from "@/lib/hooks";
import { saveSession } from "@/lib/session";
import { tenantPath } from "@/lib/tenant";
import { useTenant } from "./tenant-provider";
import { TenantSwitcher } from "./tenant-switcher";
import { Button } from "./ui/button";
import { BrandLogo } from "./brand-logo";

export function PublicShell({ children }: { children: React.ReactNode }) {
  const { tenantSlug, tenant } = useTenant();
  const session = useSession(tenantSlug);
  const pathname = usePathname();

  const homeHref = tenantSlug ? tenantPath(tenantSlug) : "/";
  const eventsHref = tenantSlug ? tenantPath(tenantSlug, "eventos") : "/eventos";
  const bookingsHref = tenantSlug
    ? tenantPath(tenantSlug, "reservas")
    : "/mis-reservas";
  const adminHref = tenantSlug ? tenantPath(tenantSlug, "admin") : "/admin";
  const loginHref = tenantSlug
    ? tenantPath(tenantSlug, "ingresar")
    : "/ingresar";
  const registerHref = tenantSlug
    ? tenantPath(tenantSlug, "registro")
    : "/registro";

  const isAuthPage =
    pathname === "/ingresar" ||
    pathname === "/registro" ||
    (Boolean(tenantSlug) &&
      (pathname === loginHref || pathname === registerHref));

  if (isAuthPage) {
    return (
      <div className="auth-site">
        <a className="skip-link" href="#contenido">
          Saltar al contenido
        </a>
        <div id="contenido">{children}</div>
      </div>
    );
  }

  const isAdmin = session?.user.role === "ADMIN";
  const isCatalogActive =
    pathname === homeHref ||
    pathname === eventsHref ||
    pathname.startsWith(`${eventsHref}/`) ||
    pathname.startsWith("/eventos");
  const isBookingsActive =
    pathname === bookingsHref ||
    pathname.startsWith(`${bookingsHref}/`) ||
    pathname === "/mis-reservas" ||
    pathname.startsWith("/reservas");

  return (
    <div className="public-site">
      <a className="skip-link" href="#contenido">
        Saltar al contenido
      </a>
      <header className="site-header">
        <div className="container header-inner">
          <Link className="brand" href={homeHref} aria-label="Butaca, inicio">
            <BrandLogo size={32} />
            <span>
              butaca<span className="brand-dot">.</span>
            </span>
          </Link>
          {tenantSlug && (
            <div className="tenant-header-meta">
              <TenantSwitcher />
            </div>
          )}
          <nav aria-label="Navegación principal">
            {!isAdmin && (
              <>
                <Link
                  href={homeHref}
                  aria-current={isCatalogActive ? "page" : undefined}
                >
                  Eventos
                </Link>
                <Link
                  href={bookingsHref}
                  aria-current={isBookingsActive ? "page" : undefined}
                >
                  Mis reservas
                </Link>
              </>
            )}
            {isAdmin && (
              <Link href={adminHref}>
                <ShieldCheck size={16} />
                Panel de administración
              </Link>
            )}
            <Link href="/" className="tenant-all-link">
              <ArrowLeftRight size={14} />
              Organizaciones
            </Link>
          </nav>
          <div className="header-account">
            {session ? (
              <>
                <span className="account-name">
                  <UserRound size={16} />
                  {session.user.name || session.user.email}
                </span>
                <Button
                  variant="ghost"
                  size="icon"
                  aria-label="Cerrar sesión"
                  onClick={() => saveSession(null, tenantSlug)}
                >
                  <LogOut />
                </Button>
              </>
            ) : (
              <>
                <Link className="account-name" href={registerHref}>
                  Crear cuenta
                </Link>
                <Link className="button-link" href={loginHref}>
                  Iniciar sesión
                </Link>
              </>
            )}
          </div>
        </div>
      </header>
      <div id="contenido">{children}</div>
      <footer className="site-footer">
        <div className="container">
          <Link className="brand" href={homeHref}>
            <BrandLogo size={26} />
            <span>
              butaca<span className="brand-dot">.</span>
            </span>
          </Link>
          <p>
            {tenant?.name
              ? `${tenant.name}${tenant.branding?.tagline ? ` · ${tenant.branding.tagline}` : ""}`
              : "Encuentra tu evento. Elige tu lugar. Vive el momento."}
          </p>
          <span>Compra segura · Precios en USD · Hora de Ecuador</span>
        </div>
      </footer>
    </div>
  );
}
