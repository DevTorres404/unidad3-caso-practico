"use client";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { LogOut, UserRound, ShieldCheck } from "lucide-react";
import { useSession } from "@/lib/hooks";
import { saveSession } from "@/lib/session";
import { Button } from "./ui/button";
import { BrandLogo } from "./brand-logo";
export function PublicShell({ children }: { children: React.ReactNode }) {
  const session = useSession();
  const pathname = usePathname();
  if (pathname === "/ingresar" || pathname === "/registro") {
    return (
      <div className="auth-site">
        <a className="skip-link" href="#contenido">
          Saltar al contenido
        </a>
        <div id="contenido">{children}</div>
      </div>
    );
  }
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
              aria-current={
                pathname === "/" || pathname.startsWith("/eventos")
                  ? "page"
                  : undefined
              }
            >
              Eventos
            </Link>
            <Link
              href="/mis-reservas"
              aria-current={
                pathname === "/mis-reservas" || pathname.startsWith("/reservas")
                  ? "page"
                  : undefined
              }
            >
              Mis reservas
            </Link>
            {session?.user.role === "ADMIN" && (
              <Link href="/admin">
                <ShieldCheck size={16} />
                Administración
              </Link>
            )}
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
                  onClick={() => saveSession(null)}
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
