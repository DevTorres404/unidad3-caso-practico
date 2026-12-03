"use client";
import { useState, useRef, type FormEvent } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import { ArrowRight, ShieldCheck, Ticket } from "lucide-react";
import { api, ApiError } from "@/lib/api";
import type { User } from "@/lib/models";
import { saveSession } from "@/lib/session";
import { safeReturnPath } from "@/lib/rules";
import { Button } from "@/components/ui/button";
import { ErrorPanel } from "@/components/feedback";
export function Login() {
  const [email, setEmail] = useState("user1@ticketing.test");
  const [password, setPassword] = useState("password");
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
        <Ticket size={42} />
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
        <p className="muted">Usa una de las cuentas de demostración.</p>
        <div className="demo-users" aria-label="Seleccionar usuario de prueba">
          {[1, 2, 3, 4].map((n) => (
            <button
              key={n}
              type="button"
              className={email === `user${n}@ticketing.test` ? "active" : ""}
              onClick={() => setEmail(`user${n}@ticketing.test`)}
            >
              Usuario {n}
            </button>
          ))}
          <button
            type="button"
            className={email === "admin@ticketing.test" ? "active" : ""}
            onClick={() => setEmail("admin@ticketing.test")}
          >
            Administrador
          </button>
        </div>
        <form onSubmit={submit}>
          <label>
            Correo electrónico
            <input
              type="email"
              value={email}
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
        <p className="small muted">
          Contraseña de demostración: <strong>password</strong>
        </p>
      </section>
    </main>
  );
}
