"use client";
import type { ReactNode } from "react";
import Link from "next/link";
import {
  ArrowLeft,
  ArrowRight,
  Building2,
  ShieldCheck,
  Sparkles,
  Ticket,
} from "lucide-react";
import { BrandLogo } from "@/components/brand-logo";
import { useTenant } from "@/components/tenant-provider";
import { tenantPath } from "@/lib/tenant";

export function AuthFrame({
  children,
  eyebrow,
  title,
  intro,
}: {
  children: ReactNode;
  eyebrow: string;
  title: ReactNode;
  intro: string;
}) {
  const { tenantSlug, tenant } = useTenant();
  const homeHref = tenantSlug ? tenantPath(tenantSlug) : "/";

  return (
    <main className="auth-login">
      <section className="auth-login-panel" aria-labelledby="auth-title">
        <header className="auth-login-header">
          <Link href={homeHref} className="brand" aria-label="Butaca, inicio">
            <BrandLogo size={34} />
            <span>
              butaca<span className="brand-dot">.</span>
            </span>
          </Link>
          <div className="inline-actions">
            {tenantSlug && (
              <Link href="/" className="auth-back">
                <Building2 size={14} /> Cambiar organización
              </Link>
            )}
            <Link href={homeHref} className="auth-back">
              <ArrowLeft size={15} /> Explorar eventos
            </Link>
          </div>
        </header>
        <div className="auth-login-body">
          <div className="auth-welcome-icon" aria-hidden="true">
            <Ticket size={24} strokeWidth={1.6} />
          </div>
          {tenantSlug && (
            <div className="tenant-pill mb-3">
              <span
                className="tenant-dot"
                style={
                  tenant?.branding?.primary_color
                    ? { backgroundColor: tenant.branding.primary_color }
                    : undefined
                }
                aria-hidden="true"
              />
              <span>{tenant?.name || tenantSlug}</span>
            </div>
          )}
          <p className="auth-eyebrow">{eyebrow}</p>
          <h1 id="auth-title">{title}</h1>
          <p className="auth-intro">{intro}</p>
          {children}
        </div>
        <footer className="auth-login-footer">
          <span>Butaca. Vive el momento.</span>
          <span>
            <ShieldCheck size={14} /> Acceso seguro
          </span>
        </footer>
      </section>
      <aside
        className="auth-visual"
        aria-label="Vive tus mejores experiencias con Butaca"
      >
        <div className="auth-visual-content">
          <span className="auth-visual-tag">
            <Sparkles size={15} aria-hidden="true" /> MENOS RUTINA. MÁS
            MOMENTOS.
          </span>
          <div className="auth-visual-heading">
            <p>
              Hay planes.
              <br />Y hay <em>momentos.</em>
            </p>
            <span>
              Los que se cantan, se celebran
              <br />y se recuerdan para siempre.
            </span>
          </div>
          <div className="auth-experience-card">
            <div className="auth-experience-top">
              <span className="auth-ticket-mark">
                <Ticket size={24} strokeWidth={1.5} />
              </span>
              <span>
                LA MEJOR ENTRADA
                <br />
                <strong>es estar ahí.</strong>
              </span>
              <Sparkles size={23} strokeWidth={1.3} aria-hidden="true" />
            </div>
            <div className="auth-ticket-perforation" aria-hidden="true" />
            <div className="auth-experience-bottom">
              <span>Tu próximo gran recuerdo.</span>
              <ArrowRight size={19} aria-hidden="true" />
            </div>
          </div>
          <div className="auth-visual-footer">
            <span>Conciertos</span>
            <i aria-hidden="true" />
            <span>Deportes</span>
            <i aria-hidden="true" />
            <span>Espectáculos</span>
          </div>
        </div>
      </aside>
    </main>
  );
}
