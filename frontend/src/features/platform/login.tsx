"use client";

import { useRef, useState, type FormEvent } from "react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import {
  ArrowLeft,
  ArrowRight,
  Eye,
  EyeOff,
  Globe,
  LoaderCircle,
  LockKeyhole,
  Mail,
  ShieldCheck,
} from "lucide-react";
import { ApiError, platformLogin } from "@/lib/api";
import { safeReturnPath } from "@/lib/rules";
import { savePlatformSession } from "@/lib/session";
import { BrandLogo } from "@/components/brand-logo";
import { ErrorPanel } from "@/components/feedback";
import { Button } from "@/components/ui/button";

export function PlatformLogin() {
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [showPassword, setShowPassword] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>();
  const submitting = useRef(false);
  const router = useRouter();
  const params = useSearchParams();

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (submitting.current) return;
    submitting.current = true;
    setBusy(true);
    setError(undefined);
    try {
      const result = await platformLogin(email, password);
      savePlatformSession({
        token: result.token,
        user: result.user,
        expiresAt: Date.now() + result.expires_in * 1000,
      });
      router.replace(safeReturnPath(params.get("next"), "SUPER_ADMIN"));
    } catch (err) {
      setError(
        err instanceof ApiError && err.status === 401
          ? new Error("Las credenciales de plataforma no son correctas.")
          : err,
      );
    } finally {
      setBusy(false);
      submitting.current = false;
    }
  }

  return (
    <div className="auth-site">
      <a className="skip-link" href="#contenido">
        Saltar al contenido
      </a>
      <main id="contenido" className="auth-login">
        <section
          className="auth-login-panel"
          aria-labelledby="platform-auth-title"
        >
          <header className="auth-login-header">
            <Link href="/" className="brand" aria-label="Butaca, inicio">
              <BrandLogo size={34} />
              <span>
                butaca<span className="brand-dot">.</span>
              </span>
            </Link>
            <Link href="/" className="auth-back">
              <ArrowLeft size={15} /> Volver al selector
            </Link>
          </header>
          <div className="auth-login-body">
            <div className="auth-welcome-icon" aria-hidden="true">
              <Globe size={24} strokeWidth={1.6} />
            </div>
            <p className="auth-eyebrow">CONSOLA GLOBAL DE PLATAFORMA</p>
            <h1 id="platform-auth-title">
              Monitoreo y gestión
              <br />
              multitenant.
            </h1>
            <p className="auth-intro">
              Ingresa con tu cuenta de administrador de plataforma
              (SUPER_ADMIN) para gestionar organizaciones y métricas globales.
            </p>
            <form
              onSubmit={submit}
              className="auth-login-form"
              aria-busy={busy}
            >
              <div className="auth-field">
                <label htmlFor="platform-email">Correo de plataforma</label>
                <div className="auth-input-wrap">
                  <Mail size={18} aria-hidden="true" />
                  <input
                    id="platform-email"
                    type="email"
                    value={email}
                    placeholder="superadmin@platform.local"
                    onChange={(e) => setEmail(e.target.value)}
                    autoComplete="username"
                    required
                    disabled={busy}
                  />
                </div>
              </div>
              <div className="auth-field">
                <label htmlFor="platform-password">Contraseña</label>
                <div className="auth-input-wrap">
                  <LockKeyhole size={18} aria-hidden="true" />
                  <input
                    id="platform-password"
                    type={showPassword ? "text" : "password"}
                    value={password}
                    placeholder="Tu contraseña"
                    onChange={(e) => setPassword(e.target.value)}
                    autoComplete="current-password"
                    required
                    disabled={busy}
                  />
                  <button
                    type="button"
                    className="auth-password-toggle"
                    onClick={() => setShowPassword((s) => !s)}
                    aria-label={
                      showPassword ? "Ocultar contraseña" : "Mostrar contraseña"
                    }
                    aria-pressed={showPassword}
                    aria-controls="platform-password"
                    disabled={busy}
                  >
                    {showPassword ? <EyeOff size={18} /> : <Eye size={18} />}
                  </button>
                </div>
              </div>
              <ErrorPanel error={error} />
              <Button
                className="auth-submit wide"
                type="submit"
                size="lg"
                disabled={busy}
              >
                {busy ? "Ingresando…" : "Ingresar a la consola"}
                {busy ? (
                  <LoaderCircle
                    size={18}
                    className="animate-spin"
                    aria-hidden="true"
                  />
                ) : (
                  <ArrowRight size={18} aria-hidden="true" />
                )}
              </Button>
            </form>

            <div className="demo-credentials-box">
              <p className="small muted">
                Credencial demo de plataforma (contraseña:{" "}
                <code>password</code>):
              </p>
              <div className="demo-credentials-list">
                <button
                  type="button"
                  className="demo-credential-chip"
                  onClick={() => {
                    setEmail("superadmin@platform.local");
                    setPassword("password");
                    setError(undefined);
                  }}
                >
                  <span>Super Admin</span>
                  <code>superadmin@platform.local</code>
                </button>
              </div>
            </div>
          </div>
          <footer className="auth-login-footer">
            <span>Butaca · Consola de Plataforma</span>
            <span>
              <ShieldCheck size={14} /> Ámbito global
            </span>
          </footer>
        </section>
        <aside
          className="auth-visual"
          aria-label="Observabilidad y gobierno de plataforma"
        >
          <div className="auth-visual-content">
            <span className="auth-visual-tag">
              <ShieldCheck size={15} aria-hidden="true" /> GOBIERNO MULTITENANT
            </span>
            <div className="auth-visual-heading">
              <p>
                Visión global.
                <br />
                <em>Cero fugas.</em>
              </p>
              <span>
                Métricas agregadas con PostgreSQL SECURITY DEFINER y aislamiento
                estricto por organización.
              </span>
            </div>
            <div className="auth-visual-footer">
              <span>Tenants</span>
              <i aria-hidden="true" />
              <span>Métricas agregadas</span>
              <i aria-hidden="true" />
              <span>Control operativo</span>
            </div>
          </div>
        </aside>
      </main>
    </div>
  );
}
