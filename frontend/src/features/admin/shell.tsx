"use client";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import {
  CalendarDays,
  LayoutDashboard,
  ReceiptText,
  Ticket,
  LogOut,
} from "lucide-react";
import { useSession } from "@/lib/hooks";
import { clearSession } from "@/lib/session";
import { Button } from "@/components/ui/button";
import { BrandLogo } from "@/components/brand-logo";

export function AdminShell({ children }: { children: React.ReactNode }) {
  const pathname = usePathname();
  const router = useRouter();
  const session = useSession();

  const organizerName =
    session?.user.tenant_name ||
    session?.user.tenant_slug ||
    "Organización";
  const organizerSlug = session?.user.tenant_slug || "admin";

  const currentSection = pathname.includes("/ventas")
    ? "Ventas y boletos"
    : pathname.includes("/eventos")
      ? "Eventos"
      : "Resumen";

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
            {organizerName}
            <small>Organizador · {organizerSlug}</small>
          </div>
        </div>
        <div>
          <span className="eyebrow">ESPACIO DE TRABAJO</span>
          <nav aria-label="Administración">
            <Link
              className={pathname === "/admin" ? "active" : ""}
              href="/admin"
            >
              <LayoutDashboard size={17} />
              Resumen
            </Link>
            <Link
              className={pathname.startsWith("/admin/eventos") ? "active" : ""}
              href="/admin/eventos"
            >
              <CalendarDays size={17} />
              Eventos
            </Link>
            <Link
              className={pathname.startsWith("/admin/ventas") ? "active" : ""}
              href="/admin/ventas"
            >
              <ReceiptText size={17} />
              Ventas y boletos
            </Link>
          </nav>
        </div>
        <div className="sidebar-bottom">
          {organizerName}
          <br />
          <span className="small">Acceso de organizador (ADMIN)</span>
        </div>
      </aside>
      <div className="admin-main">
        <header className="admin-topbar">
          <span>
            {organizerName} <span aria-hidden>/</span> {currentSection}
          </span>
          <div className="admin-user">
            <span className="avatar">AD</span>
            <span>{session?.user.name || session?.user.email || "Administrador"}</span>
            <Button
              variant="ghost"
              size="icon"
              aria-label="Cerrar sesión"
              onClick={() => {
                clearSession();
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
