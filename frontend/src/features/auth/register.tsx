"use client";
import { useEffect, useRef, useState, type FormEvent } from "react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import {
  ArrowRight,
  UserRound,
  Mail,
  LockKeyhole,
  CheckCheck,
} from "lucide-react";
import { ApiError, register } from "@/lib/api";
import { useHydrated, useSession } from "@/lib/hooks";
import { writeSession } from "@/lib/session";
import { safeReturnPath } from "@/lib/rules";
import { Button } from "@/components/ui/button";
import { ErrorPanel, Loading } from "@/components/feedback";
import { AuthFrame } from "./auth-frame";

export function Register() {
  const ready = useHydrated();
  const session = useSession();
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

  useEffect(() => {
    if (!ready || !session) return;
    router.replace(safeReturnPath(nextParam, session.user.role));
  }, [ready, session, nextParam, router]);

  if (ready && session) {
    return <Loading text="Redirigiendo a tu espacio…" />;
  }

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
      const result = await register(
        name,
        email,
        password,
        passwordConfirmation,
      );
      writeSession({
        token: result.token,
        user: result.user,
        expiresAt: Date.now() + result.expires_in * 1000,
      });
      router.replace(safeReturnPath(nextParam, result.user.role));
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
    <AuthFrame
      eyebrow="BIENVENIDO A BUTACA"
      title={
        <>
          Tu próxima historia
          <br />
          empieza aquí.
        </>
      }
      intro="Crea tu cuenta y guarda un lugar para los próximos eventos."
    >
      <form onSubmit={submit} className="auth-login-form" aria-busy={busy}>
        <div className="auth-field">
          <label htmlFor="register-name">Nombre completo</label>
          <div className="auth-input-wrap">
            <UserRound size={18} aria-hidden="true" />
            <input
              id="register-name"
              type="text"
              value={name}
              placeholder="María Gómez"
              onChange={(e) => setName(e.target.value)}
              autoComplete="name"
              minLength={2}
              maxLength={100}
              required
              disabled={busy}
            />
          </div>
        </div>
        <div className="auth-field">
          <label htmlFor="register-email">Correo electrónico</label>
          <div className="auth-input-wrap">
            <Mail size={18} aria-hidden="true" />
            <input
              id="register-email"
              type="email"
              value={email}
              placeholder="nombre@correo.com"
              onChange={(e) => setEmail(e.target.value)}
              autoComplete="email"
              required
              disabled={busy}
            />
          </div>
        </div>
        <div className="auth-field">
          <label htmlFor="register-password">Contraseña</label>
          <div className="auth-input-wrap">
            <LockKeyhole size={18} aria-hidden="true" />
            <input
              id="register-password"
              type="password"
              value={password}
              placeholder="Mínimo 8 caracteres"
              onChange={(e) => setPassword(e.target.value)}
              autoComplete="new-password"
              minLength={8}
              maxLength={128}
              required
              disabled={busy}
            />
          </div>
        </div>
        <div className="auth-field">
          <label htmlFor="register-confirmation">Confirmar contraseña</label>
          <div className="auth-input-wrap">
            <CheckCheck size={18} aria-hidden="true" />
            <input
              id="register-confirmation"
              type="password"
              value={passwordConfirmation}
              placeholder="Repite tu contraseña"
              onChange={(e) => setPasswordConfirmation(e.target.value)}
              autoComplete="new-password"
              minLength={8}
              maxLength={128}
              required
              disabled={busy}
            />
          </div>
        </div>
        <ErrorPanel error={error} />
        <Button
          className="auth-submit wide"
          type="submit"
          size="lg"
          disabled={busy}
        >
          {busy ? "Creando cuenta…" : "Crear cuenta"}
          <ArrowRight size={18} />
        </Button>
      </form>
      <div className="auth-divider">
        <span />
        Todo empieza con un buen plan
        <span />
      </div>
      <p className="auth-signup">
        ¿Ya tienes cuenta?{" "}
        <Link href={loginHref}>
          Inicia sesión <ArrowRight size={14} />
        </Link>
      </p>
    </AuthFrame>
  );
}
