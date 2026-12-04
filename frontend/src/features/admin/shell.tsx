"use client";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import {
  CalendarDays,
  LayoutDashboard,
  ReceiptText,
  ArrowLeftRight,
  Ticket,
  LogOut,
} from "lucide-react";
import { useSession } from "@/lib/hooks";
import { saveSession } from "@/lib/session";
import { tenantPath } from "@/lib/tenant";
import { useTenant } from "@/components/tenant-provider";
import { TenantSwitcher } from "@/components/tenant-switcher";
import { Button } from "@/components/ui/button";
import { BrandLogo } from "@/components/brand-logo";

export function AdminShell({ children }: { children: React.ReactNode }) {
  const pathname = usePathname();
  const router = useRouter();
  const { tenantSlug, tenant } = useTenant();
  const session = useSession(tenantSlug);

  const adminHome = tenantSlug ? tenantPath(tenantSlug, "admin") : "/admin";
  const adminEvents = tenantSlug
    ? tenantPath(tenantSlug, "admin/eventos")
    : "/admin/eventos";
  const adminSales = tenantSlug
    ? tenantPath(tenantSlug, "admin/ventas")
    : "/admin/ventas";
  const loginHref = tenantSlug
    ? tenantPath(tenantSlug, "ingresar")
    : "/ingresar";

  const currentSection = pathname.includes("/ventas")
    ? "Ventas"
    : pathname.includes("/eventos")
      ? "Eventos"
      : "Vista general";

  return (
    <div className="admin-app">
      <a className="skip-link" href="#admin-contenido">
        Saltar al contenido
      </a>
      <aside className="admin-sidebar">
        <Link className="brand" href={adminHome}>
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
            {tenant?.name || tenantSlug || "Butaca Eventos"}
            <small>Organizador · {tenantSlug || "admin"}</small>
          </div>
        </div>
        {tenantSlug && (
          <div className="sidebar-switcher">
            <TenantSwitcher compact />
          </div>
        )}
        <div>
          <span className="eyebrow">ESPACIO DE TRABAJO</span>
          <nav aria-label="Administración">
            <Link
              className={pathname === adminHome ? "active" : ""}
              href={adminHome}
            >
              <LayoutDashboard size={17} />
              Vista general
            </Link>
            <Link
              className={pathname.startsWith(adminEvents) ? "active" : ""}
              href={adminEvents}
            >
              <CalendarDays size={17} />
              Eventos
            </Link>
            <Link
              className={pathname.startsWith(adminSales) ? "active" : ""}
              href={adminSales}
            >
              <ReceiptText size={17} />
              Ventas
            </Link>
            <Link href="/">
              <ArrowLeftRight size={17} />
              Cambiar organización
            </Link>
          </nav>
        </div>
        <div className="sidebar-bottom">
          {tenant?.name || "Administración de eventos"}
          <br />
          <span className="small">Acceso de organizador (ADMIN)</span>
        </div>
      </aside>
      <div className="admin-main">
        <header className="admin-topbar">
          <span>
            {tenant?.name || tenantSlug || "Organización"}{" "}
            <span aria-hidden>/</span> {currentSection}
          </span>
          <div className="admin-user">
            <span className="avatar">AD</span>
            <span>{session?.user.name || session?.user.email || "Administrador"}</span>
            <Button
              variant="ghost"
              size="icon"
              aria-label="Cerrar sesión"
              onClick={() => {
                saveSession(null, tenantSlug);
                router.replace(loginHref);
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
