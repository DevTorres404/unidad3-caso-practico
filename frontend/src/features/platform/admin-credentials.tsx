"use client";

import { useEffect, useId, useState } from "react";
import { Check, Copy, Eye, EyeOff, KeyRound, X } from "lucide-react";
import { Button } from "@/components/ui/button";

export interface CreatedAdminCredentials {
  organizationName: string;
  organizationSlug: string;
  adminName: string;
  email: string;
  password: string;
}

const LOWERCASE = "abcdefghijkmnopqrstuvwxyz";
const UPPERCASE = "ABCDEFGHJKLMNPQRSTUVWXYZ";
const DIGITS = "23456789";
const SYMBOLS = "!@#$%&*";
const ALL_CHARS = `${LOWERCASE}${UPPERCASE}${DIGITS}${SYMBOLS}`;

function randomIndex(max: number): number {
  const buf = new Uint32Array(1);
  crypto.getRandomValues(buf);
  return buf[0] % max;
}

export function generateStrongPassword(length = 14): string {
  const targetLength = Math.max(12, length);
  const chars = [
    LOWERCASE[randomIndex(LOWERCASE.length)],
    UPPERCASE[randomIndex(UPPERCASE.length)],
    DIGITS[randomIndex(DIGITS.length)],
    SYMBOLS[randomIndex(SYMBOLS.length)],
  ];

  while (chars.length < targetLength) {
    chars.push(ALL_CHARS[randomIndex(ALL_CHARS.length)]);
  }

  for (let i = chars.length - 1; i > 0; i--) {
    const j = randomIndex(i + 1);
    [chars[i], chars[j]] = [chars[j], chars[i]];
  }

  return chars.join("");
}

export function AdminPasswordField({
  label = "Contraseña inicial",
  value,
  onChange,
  required = true,
}: {
  label?: string;
  value: string;
  onChange: (next: string) => void;
  required?: boolean;
}) {
  const inputId = useId();
  const [revealed, setRevealed] = useState(false);

  return (
    <div className="grid gap-1.5">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <label htmlFor={inputId}>{label}</label>
        <Button
          type="button"
          variant="outline"
          size="xs"
          onClick={() => {
            onChange(generateStrongPassword(14));
            setRevealed(true);
          }}
        >
          <KeyRound size={13} />
          Generar contraseña
        </Button>
      </div>
      <div className="relative flex items-center">
        <input
          id={inputId}
          type={revealed ? "text" : "password"}
          value={value}
          onChange={(e) => onChange(e.target.value)}
          placeholder="Mínimo 8 caracteres"
          minLength={8}
          maxLength={128}
          required={required}
          className="pr-10"
        />
        <button
          type="button"
          onClick={() => setRevealed((prev) => !prev)}
          aria-label={revealed ? "Ocultar contraseña" : "Mostrar contraseña"}
          className="absolute right-2.5 inline-flex items-center justify-center rounded p-1 text-slate-500 hover:text-slate-800"
        >
          {revealed ? <EyeOff size={16} /> : <Eye size={16} />}
        </button>
      </div>
    </div>
  );
}

export function AdminCredentialsBanner({
  credentials,
  title = "Credenciales de acceso generadas",
  onDismiss,
}: {
  credentials: CreatedAdminCredentials;
  title?: string;
  onDismiss: () => void;
}) {
  const [copied, setCopied] = useState(false);

  useEffect(() => {
    if (!copied) return;
    const timer = setTimeout(() => setCopied(false), 2500);
    return () => clearTimeout(timer);
  }, [copied]);

  async function copyCredentials() {
    const text = [
      `Organización: ${credentials.organizationName} (${credentials.organizationSlug})`,
      "Ruta de acceso: /ingresar",
      `Administrador: ${credentials.adminName}`,
      `Correo: ${credentials.email}`,
      `Contraseña inicial: ${credentials.password}`,
    ].join("\n");

    try {
      if (navigator.clipboard?.writeText) {
        await navigator.clipboard.writeText(text);
      }
      setCopied(true);
    } catch {
      setCopied(false);
    }
  }

  return (
    <div className="notice" role="status" aria-live="polite">
      <div className="flex items-start justify-between gap-4">
        <div>
          <h3>{title}</h3>
          <p className="small">
            Guarda y comparte estas credenciales con el administrador de la
            organización.
          </p>
        </div>
        <Button
          type="button"
          variant="ghost"
          size="icon-sm"
          className="mt-0"
          aria-label="Cerrar confirmación de credenciales"
          onClick={onDismiss}
        >
          <X size={15} />
        </Button>
      </div>
      <dl className="mt-3 grid gap-1.5 text-sm sm:grid-cols-2">
        <div>
          <dt className="text-xs font-semibold uppercase tracking-wide opacity-75">
            Organización
          </dt>
          <dd>
            <strong>{credentials.organizationName}</strong>{" "}
            <code>{credentials.organizationSlug}</code>
          </dd>
        </div>
        <div>
          <dt className="text-xs font-semibold uppercase tracking-wide opacity-75">
            Ruta de acceso
          </dt>
          <dd>
            <code>/ingresar</code>
          </dd>
        </div>
        <div>
          <dt className="text-xs font-semibold uppercase tracking-wide opacity-75">
            Correo de acceso
          </dt>
          <dd>
            <code>{credentials.email}</code>
          </dd>
        </div>
        <div>
          <dt className="text-xs font-semibold uppercase tracking-wide opacity-75">
            Contraseña inicial
          </dt>
          <dd>
            <code>{credentials.password}</code>
          </dd>
        </div>
      </dl>
      <div className="inline-actions mt-3">
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={() => void copyCredentials()}
        >
          {copied ? <Check size={14} /> : <Copy size={14} />}
          {copied ? "Copiado" : "Copiar credenciales"}
        </Button>
      </div>
    </div>
  );
}
