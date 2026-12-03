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
export function Login() {
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>();
  const submitting = useRef(false);
  const router = useRouter();
  const params = useSearchParams();
  const nextParam = params.get("next");
  const registerHref = nextParam
    ? `/registro?next=${encodeURIComponent(nextParam)}`
    : "/registro";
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
      }>("/auth/login", { method: "POST", body: { email, password } });
      saveSession({
        token: result.token,
        user: result.user,
        expiresAt: Date.now() + result.expires_in * 1000,
      });
      router.replace(safeReturnPath(params.get("next")));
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
    <main className="container login-grid page-section">
      <section className="login-story">
        <BrandLogo size={46} />
        <span className="eyebrow">TU PRÓXIMA EXPERIENCIA</span>
        <h1>
          Hay momentos que
          <br />
          se viven en primera fila.
        </h1>
        <p>
          Accede a tus reservas y encuentra las entradas para tu próximo plan.
        </p>
        <div className="trust-line">
          <ShieldCheck size={20} />
          Tu lugar, siempre a mano.
        </div>
      </section>
      <section className="form-card">
        <span className="eyebrow">BIENVENIDO A BUTACA</span>
        <h2>Inicia sesión</h2>
        <p className="muted">
          Ingresa con tu correo electrónico y contraseña para continuar.
        </p>
        <form onSubmit={submit}>
          <label>
            Correo electrónico
            <input
              type="email"
              value={email}
              placeholder="nombre@correo.com"
              onChange={(e) => setEmail(e.target.value)}
              autoComplete="username"
              required
            />
          </label>
          <label>
            Contraseña
            <input
              type="password"
              value={password}
              placeholder="••••••••"
              onChange={(e) => setPassword(e.target.value)}
              autoComplete="current-password"
              required
            />
          </label>
          <ErrorPanel error={error} />
          <Button className="wide" type="submit" size="lg" disabled={busy}>
            {busy ? "Ingresando…" : "Iniciar sesión"}
            <ArrowRight size={18} />
          </Button>
        </form>
        <p className="muted" style={{ marginTop: "1rem", textAlign: "center" }}>
          ¿No tienes cuenta?{" "}
          <Link href={registerHref} style={{ textDecoration: "underline" }}>
            Crear cuenta
          </Link>
        </p>
      </section>
    </main>
  );
}
