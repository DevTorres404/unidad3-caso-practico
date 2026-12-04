"use client";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import {
  CalendarDays,
  LayoutDashboard,
  ArrowUpRight,
  Ticket,
  LogOut,
  ChevronsUpDown,
} from "lucide-react";
import { useSession } from "@/lib/hooks";
import { saveSession } from "@/lib/session";
import { Button } from "@/components/ui/button";
import { BrandLogo } from "@/components/brand-logo";
// Sidebar, workspace switcher and bordered header adapted from the Chronicle mockup.
export function AdminShell({ children }: { children: React.ReactNode }) {
  const pathname = usePathname();
  const router = useRouter();
  const session = useSession();
  return (
    <div className="admin-app">
      <a className="skip-link" href="#admin-contenido">
        Saltar al contenido
      </a>
      <aside className="admin-sidebar">
        <Link className="brand" href="/admin">
          <BrandLogo size={28} />
          <span>
            butaca<span className="brand-dot">.</span>
          </span>
        </Link>
        <div className="workspace-label">
          <span>
            <Ticket size={17} />
          </span>
          <div>
            Butaca Eventos<small>Espacio de administración</small>
          </div>
          <ChevronsUpDown size={14} />
        </div>
        <div>
          <span className="eyebrow">ESPACIO DE TRABAJO</span>
          <nav aria-label="Administración">
            <Link
              className={pathname === "/admin" ? "active" : ""}
              href="/admin"
            >
              <LayoutDashboard size={17} />
              Vista general
            </Link>
            <Link
              className={pathname.startsWith("/admin/eventos") ? "active" : ""}
              href="/admin/eventos"
            >
              <CalendarDays size={17} />
              Eventos
            </Link>
            <Link href="/">
              <ArrowUpRight size={17} />
              Ir al sitio público
            </Link>
          </nav>
        </div>
        <div className="sidebar-bottom">
          Administración de eventos
          <br />
          <span className="small">Acceso de administrador</span>
        </div>
      </aside>
      <div className="admin-main">
        <header className="admin-topbar">
          <span>
            Espacio de trabajo <span aria-hidden>/</span>{" "}
            {pathname.includes("eventos") ? "Eventos" : "Vista general"}
          </span>
          <div className="admin-user">
            <span className="avatar">AD</span>
            <span>{session?.user.name || "Administrador"}</span>
            <Button
              variant="ghost"
              size="icon"
              aria-label="Cerrar sesión"
              onClick={() => {
                saveSession(null);
                router.replace("/ingresar");
              }}
            >
              <LogOut size={16} />
            </Button>
          </div>
        </header>
        <main id="admin-contenido" className="admin-content">
          {children}
        </main>
      </div>
    </div>
  );
}
