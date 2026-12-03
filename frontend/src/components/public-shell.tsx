"use client";
import Link from "next/link";
import { Ticket, LogOut, UserRound, ShieldCheck } from "lucide-react";
import { useSession } from "@/lib/hooks";
import { saveSession } from "@/lib/session";
import { Button } from "./ui/button";
export function PublicShell({ children }: { children: React.ReactNode }) {
  const session = useSession();
  return (
    <div className="public-site">
      <a className="skip-link" href="#contenido">
        Saltar al contenido
      </a>
      <header className="site-header">
        <div className="container header-inner">
          <Link className="brand" href="/" aria-label="Butaca, inicio">
            <Ticket size={30} />
            <span>
              butaca<span className="brand-dot">.</span>
            </span>
          </Link>
          <nav aria-label="Navegación principal">
            <Link href="/">Eventos</Link>
            <Link href="/mis-reservas">Mis reservas</Link>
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
              <Link className="button-link" href="/ingresar">
                Iniciar sesión
              </Link>
            )}
          </div>
        </div>
      </header>
      <div id="contenido">{children}</div>
      <footer className="site-footer">
        <div className="container">
          <Link className="brand" href="/">
            <Ticket size={24} />
            butaca.
          </Link>
          <p>Encuentra tu evento. Elige tu lugar. Vive el momento.</p>
          <span>Pagos de demostración · Precios en USD · Hora de Ecuador</span>
        </div>
      </footer>
    </div>
  );
}
