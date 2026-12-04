"use client";
import { useEffect } from "react";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { LogOut, UserRound } from "lucide-react";
import { useHydrated, useSession } from "@/lib/hooks";
import { clearSession } from "@/lib/session";
import { Button } from "./ui/button";
import { BrandLogo } from "./brand-logo";

export function PublicShell({ children }: { children: React.ReactNode }) {
  const ready = useHydrated();
  const session = useSession();
  const pathname = usePathname();
  const router = useRouter();

  const isAuthPage = pathname === "/ingresar" || pathname === "/registro";

  const isAdmin = ready && session?.user.role === "ADMIN";
  const isSuperAdmin = ready && session?.user.role === "SUPER_ADMIN";

  useEffect(() => {
    if (isAuthPage || !ready) return;
    if (isAdmin) {
      router.replace("/admin");
    } else if (isSuperAdmin) {
      router.replace("/platform");
    }
  }, [isAuthPage, ready, isAdmin, isSuperAdmin, router]);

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

  if (isAdmin || isSuperAdmin) {
    return null;
  }

  const isCustomer = ready && session?.user.role === "USER";
  const isCatalogActive =
    pathname === "/" ||
    pathname === "/eventos" ||
    pathname.startsWith("/eventos/");
  const isBookingsActive =
    pathname === "/mis-reservas" || pathname.startsWith("/reservas");

  return (
    <div className="public-site">
      <a className="skip-link" href="#contenido">
        Saltar al contenido
      </a>
      <header className="site-header">
        <div className="container header-inner">
          <Link className="brand" href="/" aria-label="Butaca, inicio">
            <BrandLogo size={32} />
            <span>
              butaca<span className="brand-dot">.</span>
            </span>
          </Link>
          <nav aria-label="Navegación principal">
            <Link
              href="/"
              aria-current={isCatalogActive ? "page" : undefined}
            >
              Eventos
            </Link>
            {isCustomer && (
              <Link
                href="/mis-reservas"
                aria-current={isBookingsActive ? "page" : undefined}
              >
                Mis reservas
              </Link>
            )}
          </nav>
          <div className="header-account">
            {ready && session ? (
              <>
                <span className="account-name">
                  <UserRound size={16} />
                  {session.user.name || session.user.email}
                </span>
                <Button
                  variant="ghost"
                  size="icon"
                  aria-label="Cerrar sesión"
                  onClick={() => {
                    clearSession();
                    router.replace("/ingresar");
                  }}
                >
                  <LogOut />
                </Button>
              </>
            ) : (
              <>
                <Link className="account-name" href="/registro">
                  Crear cuenta
                </Link>
                <Link className="button-link" href="/ingresar">
                  Ingresar
                </Link>
              </>
            )}
          </div>
        </div>
      </header>
      <div id="contenido">{children}</div>
      <footer className="site-footer">
        <div className="container">
          <Link className="brand" href="/">
            <BrandLogo size={26} />
            <span>
              butaca<span className="brand-dot">.</span>
            </span>
          </Link>
          <p>Encuentra tu evento. Elige tu lugar. Vive el momento.</p>
          <span>Compra segura · Precios en USD · Hora de Ecuador</span>
        </div>
      </footer>
    </div>
  );
}
