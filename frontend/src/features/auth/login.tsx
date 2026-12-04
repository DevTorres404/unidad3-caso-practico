"use client";
import { useState, useRef, type FormEvent } from "react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import {
  ArrowRight,
  Eye,
  EyeOff,
  LockKeyhole,
  Mail,
  LoaderCircle,
} from "lucide-react";
import { api, ApiError } from "@/lib/api";
import type { User } from "@/lib/models";
import { saveSession } from "@/lib/session";
import { safeReturnPath } from "@/lib/rules";
import { demoAccountsForTenant, tenantPath } from "@/lib/tenant";
import { useTenant } from "@/components/tenant-provider";
import { Button } from "@/components/ui/button";
import { ErrorPanel } from "@/components/feedback";
import { AuthFrame } from "./auth-frame";

export function Login() {
  const { tenantSlug, tenant } = useTenant();
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [busy, setBusy] = useState(false);
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState<unknown>();
  const submitting = useRef(false);
  const router = useRouter();
  const params = useSearchParams();
  const nextParam = params.get("next");

  const registerBase = tenantSlug
    ? tenantPath(tenantSlug, "registro")
    : "/registro";
  const registerHref = nextParam
    ? `${registerBase}?next=${encodeURIComponent(nextParam)}`
    : registerBase;

  const demoAccounts = tenantSlug ? demoAccountsForTenant(tenantSlug) : [];

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (submitting.current) return;
    submitting.current = true;
    setBusy(true);
    setError(undefined);
    try {
      const result = await api<{
        token: string;
        user: User;
        expires_in: number;
      }>("/auth/login", {
        method: "POST",
        tenantSlug,
        body: { email, password },
      });
      const targetSlug = result.user.tenant_slug ?? tenantSlug;
      saveSession(
        {
          token: result.token,
          user: result.user,
          expiresAt: Date.now() + result.expires_in * 1000,
        },
        targetSlug,
      );
      router.replace(safeReturnPath(nextParam, result.user.role, targetSlug));
    } catch (error) {
      setError(
        error instanceof ApiError && error.status === 401
          ? new Error("El correo o la contraseña no son correctos.")
          : error,
      );
    } finally {
      setBusy(false);
      submitting.current = false;
    }
  }

  return (
    <AuthFrame
      eyebrow="TU LUGAR ESTÁ AQUÍ"
      title={
        <>
          Qué bueno
          <br />
          volver a verte.
        </>
      }
      intro={
        tenant?.name
          ? `Inicia sesión en ${tenant.name} para continuar.`
          : "Inicia sesión y sigue donde empieza tu próximo gran momento."
      }
    >
      <form onSubmit={submit} className="auth-login-form" aria-busy={busy}>
        <div className="auth-field">
          <label htmlFor="login-email">Correo electrónico</label>
          <div className="auth-input-wrap">
            <Mail size={18} aria-hidden="true" />
            <input
              id="login-email"
              type="email"
              value={email}
              placeholder="nombre@correo.com"
              onChange={(e) => setEmail(e.target.value)}
              autoComplete="username"
              required
              disabled={busy}
            />
          </div>
        </div>
        <div className="auth-field">
          <label htmlFor="login-password">Contraseña</label>
          <div className="auth-input-wrap">
            <LockKeyhole size={18} aria-hidden="true" />
            <input
              id="login-password"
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
              onClick={() => setShowPassword((show) => !show)}
              aria-label={
                showPassword ? "Ocultar contraseña" : "Mostrar contraseña"
              }
              aria-pressed={showPassword}
              aria-controls="login-password"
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
          {busy ? "Ingresando…" : "Iniciar sesión"}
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

      {demoAccounts.length > 0 && (
        <div className="demo-credentials-box">
          <p className="small muted">
            Cuentas de demostración para <strong>{tenant?.name || tenantSlug}</strong>{" "}
            (contraseña: <code>password</code>):
          </p>
          <div className="demo-credentials-list">
            {demoAccounts.map((account) => (
              <button
                key={account.email}
                type="button"
                className="demo-credential-chip"
                onClick={() => {
                  setEmail(account.email);
                  setPassword(account.password);
                  setError(undefined);
                }}
              >
                <span>{account.label}</span>
                <code>{account.email}</code>
              </button>
            ))}
          </div>
        </div>
      )}

      <div className="auth-divider">
        <span />
        Tu próxima experiencia te espera
        <span />
      </div>
      <p className="auth-signup">
        ¿Todavía no tienes cuenta?{" "}
        <Link href={registerHref}>
          Crear cuenta <ArrowRight size={14} />
        </Link>
      </p>
    </AuthFrame>
  );
}
