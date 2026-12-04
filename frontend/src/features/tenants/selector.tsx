"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { ArrowRight, Building2, ShieldCheck, Sparkles } from "lucide-react";
import { listTenants } from "@/lib/api";
import { useHydrated, usePlatformSession } from "@/lib/hooks";
import type { Tenant } from "@/lib/models";
import { tenantPath } from "@/lib/tenant";
import { BrandLogo } from "@/components/brand-logo";
import { Empty, ErrorPanel, Loading } from "@/components/feedback";
import { Card, CardContent } from "@/components/ui/card";

interface TenantsState {
  loaded: boolean;
  tenants: Tenant[];
  error?: unknown;
}

export function TenantSelector() {
  const ready = useHydrated();
  const platformSession = usePlatformSession();
  const [revision, setRevision] = useState(0);
  const [state, setState] = useState<TenantsState>({
    loaded: false,
    tenants: [],
  });

  useEffect(() => {
    let cancelled = false;
    void listTenants()
      .then((tenants) => {
        if (!cancelled) setState({ loaded: true, tenants });
      })
      .catch((error) => {
        if (!cancelled) setState({ loaded: true, tenants: [], error });
      });
    return () => {
      cancelled = true;
    };
  }, [revision]);

  const refresh = useCallback(() => {
    setState((prev) => ({ ...prev, loaded: false, error: undefined }));
    setRevision((v) => v + 1);
  }, []);

  const platformHref =
    ready && platformSession?.user.role === "SUPER_ADMIN"
      ? "/platform"
      : "/platform/ingresar";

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
            <span className="muted small">
              Plataforma multitenant de venta y reserva de entradas
            </span>
          </nav>
          <div className="header-account">
            <Link className="button-link secondary" href={platformHref}>
              <ShieldCheck size={16} />
              Consola de plataforma
            </Link>
          </div>
        </div>
      </header>

      <main id="contenido">
        <section className="catalog-hero">
          <div className="container">
            <span className="eyebrow">
              <Sparkles size={14} aria-hidden />
              SELECCIONA UNA ORGANIZACIÓN
            </span>
            <h1>
              Elige tu cartelera
              <br />
              <span>y vive el momento.</span>
            </h1>
            <p>
              Cada organizador cuenta con su propio catálogo, localidades,
              reservas y entradas verificadas.
            </p>
          </div>
        </section>

        <section className="container page-section">
          <div className="section-heading">
            <div>
              <span className="eyebrow">ORGANIZACIONES ACTIVAS</span>
              <h2>Espacios disponibles</h2>
            </div>
            {state.loaded && !state.error && (
              <span className="muted small">
                {state.tenants.length} organizaciones activas
              </span>
            )}
          </div>

          <ErrorPanel error={state.error} retry={refresh} />
          {!state.loaded && <Loading text="Cargando organizaciones…" />}
          {state.loaded && !state.error && state.tenants.length === 0 && (
            <Empty title="No hay organizaciones activas en este momento">
              <p>
                Un administrador de plataforma puede crear o activar
                organizaciones desde la consola global.
              </p>
              <Link className="button-link" href={platformHref}>
                Ir a consola de plataforma
              </Link>
            </Empty>
          )}

          <div className="tenant-grid">
            {state.tenants.map((tenant) => {
              const accent = tenant.branding?.primary_color || "#0a56ea";
              return (
                <Card
                  key={tenant.id}
                  className="tenant-card"
                  style={{ borderTop: `4px solid ${accent}` }}
                >
                  <CardContent className="tenant-card-body">
                    <div className="tenant-card-head">
                      <span
                        className="tenant-avatar"
                        style={{ backgroundColor: `${accent}18`, color: accent }}
                      >
                        <Building2 size={22} />
                      </span>
                      <div>
                        <span className="eyebrow" style={{ marginBottom: 4 }}>
                          /t/{tenant.slug}
                        </span>
                        <h3>{tenant.name}</h3>
                      </div>
                    </div>
                    <p className="muted small">
                      {tenant.branding?.tagline ||
                        "Eventos, localidades y entradas digitales verificadas."}
                    </p>
                    <div className="tenant-card-actions">
                      <Link
                        className="button-link"
                        href={tenantPath(tenant.slug)}
                      >
                        Explorar cartelera
                        <ArrowRight size={16} />
                      </Link>
                      <Link
                        className="button-link secondary"
                        href={tenantPath(tenant.slug, "ingresar")}
                      >
                        Iniciar sesión
                      </Link>
                    </div>
                  </CardContent>
                </Card>
              );
            })}
          </div>
        </section>
      </main>

      <footer className="site-footer">
        <div className="container">
          <Link className="brand" href="/">
            <BrandLogo size={26} />
            <span>
              butaca<span className="brand-dot">.</span>
            </span>
          </Link>
          <p>Aislamiento lógico por organización · PostgreSQL RLS · Redis</p>
          <Link href={platformHref} className="small muted">
            Consola de plataforma
          </Link>
        </div>
      </footer>
    </div>
  );
}
