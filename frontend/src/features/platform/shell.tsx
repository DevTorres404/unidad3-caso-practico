"use client";

import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import {
  Globe,
  LayoutDashboard,
  LogOut,
  ShieldCheck,
} from "lucide-react";
import { useSession } from "@/lib/hooks";
import { clearSession } from "@/lib/session";
import { BrandLogo } from "@/components/brand-logo";
import { Button } from "@/components/ui/button";

export function PlatformShell({ children }: { children: React.ReactNode }) {
  const pathname = usePathname();
  const router = useRouter();
  const session = useSession();

  return (
    <div className="admin-app">
      <a className="skip-link" href="#platform-contenido">
        Saltar al contenido
      </a>
      <aside className="admin-sidebar">
        <Link className="brand" href="/platform">
          <BrandLogo size={28} />
          <span>
            butaca<span className="brand-dot">.</span>
          </span>
        </Link>
        <div className="workspace-label">
          <span>
            <Globe size={17} />
          </span>
          <div>
            Plataforma Global<small>Supervisión multitenant</small>
          </div>
        </div>
        <div>
          <span className="eyebrow">CONSOLA GLOBAL</span>
          <nav aria-label="Consola de plataforma">
            <Link
              className={
                pathname === "/platform" ||
                pathname.startsWith("/platform/tenants")
                  ? "active"
                  : ""
              }
              href="/platform"
            >
              <LayoutDashboard size={17} />
              Monitoreo global
            </Link>
          </nav>
        </div>
        <div className="sidebar-bottom">
          Monitoreo agregado sin PII
          <br />
          <span className="small">Rol SUPER_ADMIN</span>
        </div>
      </aside>
      <div className="admin-main">
        <header className="admin-topbar">
          <span className="inline-actions">
            <ShieldCheck size={15} aria-hidden />
            Consola de plataforma <span aria-hidden>/</span>{" "}
            {pathname.startsWith("/platform/tenants/")
              ? "Detalle de organización"
              : "Monitoreo global"}
          </span>
          <div className="admin-user">
            <span className="avatar">SA</span>
            <span>{session?.user.email || "superadmin@platform.local"}</span>
            <Button
              variant="ghost"
              size="icon"
              aria-label="Cerrar sesión de plataforma"
              onClick={() => {
                clearSession();
                router.replace("/ingresar");
              }}
            >
              <LogOut size={16} />
            </Button>
          </div>
        </header>
        <main id="platform-contenido" className="admin-content">
          {children}
        </main>
      </div>
    </div>
  );
}
