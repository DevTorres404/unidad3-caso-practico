"use client";
import { useState, useRef, type FormEvent } from "react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { ArrowRight, ShieldCheck } from "lucide-react";
import { api, ApiError } from "@/lib/api";
import type { User } from "@/lib/models";
import { saveSession } from "@/lib/session";
import { safeReturnPath } from "@/lib/rules";
import { Button } from "@/components/ui/button";
import { ErrorPanel } from "@/components/feedback";
import { BrandLogo } from "@/components/brand-logo";

export function Register() {
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [passwordConfirmation, setPasswordConfirmation] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>();
  const submitting = useRef(false);
  const router = useRouter();
  const params = useSearchParams();
  const nextParam = params.get("next");
  const loginHref = nextParam
    ? `/ingresar?next=${encodeURIComponent(nextParam)}`
    : "/ingresar";

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (submitting.current) return;
    if (password !== passwordConfirmation) {
      setError(new Error("Las contraseñas no coinciden."));
      return;
    }
    submitting.current = true;
    setBusy(true);
    setError(undefined);
    try {
      const result = await api<{
        token: string;
        user: User;
        expires_in: number;
      }>("/auth/register", {
        method: "POST",
        body: {
          name,
          email,
          password,
          password_confirmation: passwordConfirmation,
        },
      });
      saveSession({
        token: result.token,
        user: result.user,
        expiresAt: Date.now() + result.expires_in * 1000,
      });
      router.replace(safeReturnPath(nextParam));
    } catch (error) {
      setError(
        error instanceof ApiError && error.status === 409
          ? new Error("Ya existe una cuenta registrada con ese correo.")
          : error,
      );
    } finally {
      setBusy(false);
      submitting.current = false;
    }
  }

  return (
    <main className="container login-grid page-section">
      <section className="login-story">
        <BrandLogo size={46} />
        <span className="eyebrow">ÚNETE A BUTACA</span>
        <h1>
          Tu cuenta lista
          <br />
          en segundos.
        </h1>
        <p>
          Crea tu cuenta para reservar tus asientos favoritos y gestionar tus
          entradas desde un solo lugar.
        </p>
        <div className="trust-line">
          <ShieldCheck size={20} />
          Acceso inmediato a tus reservas y boletos.
        </div>
      </section>
      <section className="form-card">
        <span className="eyebrow">NUEVA CUENTA</span>
        <h2>Crear cuenta</h2>
        <p className="muted">
          Completa tus datos para comenzar a reservar tus próximas entradas.
        </p>
        <form onSubmit={submit}>
          <label>
            Nombre completo
            <input
              type="text"
              value={name}
              placeholder="María Gómez"
              onChange={(e) => setName(e.target.value)}
              autoComplete="name"
              minLength={2}
              maxLength={100}
              required
            />
          </label>
          <label>
            Correo electrónico
            <input
              type="email"
              value={email}
              placeholder="nombre@correo.com"
              onChange={(e) => setEmail(e.target.value)}
              autoComplete="email"
              required
            />
          </label>
          <label>
            Contraseña
            <input
              type="password"
              value={password}
              placeholder="Mínimo 8 caracteres"
              onChange={(e) => setPassword(e.target.value)}
              autoComplete="new-password"
              minLength={8}
              maxLength={128}
              required
            />
          </label>
          <label>
            Confirmar contraseña
            <input
              type="password"
              value={passwordConfirmation}
              placeholder="Repite tu contraseña"
              onChange={(e) => setPasswordConfirmation(e.target.value)}
              autoComplete="new-password"
              minLength={8}
              maxLength={128}
              required
            />
          </label>
          <ErrorPanel error={error} />
          <Button className="wide" type="submit" size="lg" disabled={busy}>
            {busy ? "Creando cuenta…" : "Crear cuenta"}
            <ArrowRight size={18} />
          </Button>
        </form>
        <p className="muted" style={{ marginTop: "1rem", textAlign: "center" }}>
          ¿Ya tienes cuenta?{" "}
          <Link href={loginHref} style={{ textDecoration: "underline" }}>
            Inicia sesión
          </Link>
        </p>
      </section>
    </main>
  );
}
