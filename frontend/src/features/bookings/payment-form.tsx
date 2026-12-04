"use client";
import { useRef, useState } from "react";
import { CreditCard, Landmark, WalletCards } from "lucide-react";
import { api, ApiError } from "@/lib/api";
import { useSession } from "@/lib/hooks";
import {
  intentStorage,
  paymentIntentKey,
  readIntent,
} from "@/lib/intents";
import { intentFor, money, secondsRemaining, type Intent } from "@/lib/rules";
import type {
  Booking,
  Envelope,
  Payment,
  PaymentMethod,
  SimulationMode,
} from "@/lib/models";
import { useTenant } from "@/components/tenant-provider";
import { useNow } from "@/components/countdown";
import { ErrorPanel } from "@/components/feedback";
import { Button } from "@/components/ui/button";

interface PaymentInput {
  booking_id: string;
  amount_cents: number;
  currency: string;
  payment_method: PaymentMethod;
  simulation_mode: SimulationMode;
}

export function PaymentForm({
  booking,
  onProcessed,
}: {
  booking: Booking;
  onProcessed: () => void;
}) {
  const { tenantSlug } = useTenant();
  const session = useSession(tenantSlug);
  const now = useNow();
  const scopeTenant = session?.user.tenant_slug ?? tenantSlug ?? "default";
  const scope = paymentIntentKey(scopeTenant, booking.id);
  const [attempt, setAttempt] = useState<Intent<PaymentInput> | null>(() =>
    readIntent<PaymentInput>(scope),
  );
  const [method, setMethod] = useState<PaymentMethod>(
    attempt?.payload.payment_method ?? "SIMULATED_CARD",
  );
  const [mode, setMode] = useState<SimulationMode>(
    attempt?.payload.simulation_mode ?? "APPROVE",
  );
  const [payment, setPayment] = useState<Payment>();
  const [error, setError] = useState<unknown>();
  const [busy, setBusy] = useState(false);
  const [retryAt, setRetryAt] = useState(0);
  const inFlight = useRef(false);
  const expired = secondsRemaining(booking.expires_at, now) === 0;

  async function pay() {
    if (
      inFlight.current ||
      expired ||
      payment ||
      now < retryAt ||
      booking.status !== "PENDING"
    )
      return;
    inFlight.current = true;
    setBusy(true);
    setError(undefined);
    const intent =
      attempt ??
      intentFor(
        scope,
        {
          booking_id: booking.id,
          amount_cents: booking.total_amount_cents,
          currency: booking.currency,
          payment_method: method,
          simulation_mode: mode,
        },
        intentStorage,
      );
    setAttempt(intent);
    try {
      const result = await api<Envelope<Payment>>("/payments", {
        method: "POST",
        authenticated: true,
        tenantSlug,
        body: intent.payload,
        idempotencyKey: intent.key,
      });
      setPayment(result.data);
      onProcessed();
    } catch (error) {
      setError(error);
      if (error instanceof ApiError) {
        if (error.retryAfter) setRetryAt(Date.now() + error.retryAfter * 1000);
        if ([400, 401, 403, 404, 422].includes(error.status)) {
          intentStorage.removeItem(scope);
          setAttempt(null);
        }
        if (error.status === 409) {
          try {
            const history = await api<Envelope<Payment[]>>(
              `/bookings/${booking.id}/payments`,
              { authenticated: true, tenantSlug },
            );
            const approved = history.data.find(
              (item) => item.status === "APPROVED",
            );
            if (approved) {
              setPayment(approved);
              setError(undefined);
            }
          } catch {
            /* Preserve the original error and intention. */
          }
          onProcessed();
        }
      }
    } finally {
      inFlight.current = false;
      setBusy(false);
    }
  }

  if (payment)
    return (
      <div
        className={`notice ${payment.status === "REJECTED" ? "notice-danger" : ""}`}
        role="status"
      >
        <h3>
          {payment.status === "APPROVED"
            ? "Pago aprobado"
            : payment.status === "REJECTED"
              ? "Pago rechazado"
              : "Pago en proceso"}
        </h3>
        <p>
          {payment.status === "APPROVED"
            ? "Estamos confirmando tu reserva y preparando las entradas. No realices otro pago."
            : "El pago no fue aprobado. Estamos liberando los asientos de esta reserva."}
        </p>
      </div>
    );

  return (
    <section className="payment-panel">
      <h2>Completa tu reserva</h2>
      <p className="muted">
        Pasarela en modo pruebas: no ingreses datos bancarios reales.
      </p>
      <fieldset disabled={busy || Boolean(attempt) || expired}>
        <legend>Método de pago</legend>
        <div className="payment-methods">
          {(
            [
              { value: "SIMULATED_CARD", label: "Tarjeta", Icon: CreditCard },
              {
                value: "SIMULATED_WALLET",
                label: "Billetera",
                Icon: WalletCards,
              },
              {
                value: "SIMULATED_TRANSFER",
                label: "Transferencia",
                Icon: Landmark,
              },
            ] as const
          ).map(({ value, label, Icon }) => (
            <label key={value} className={method === value ? "active" : ""}>
              <input
                type="radio"
                name="payment-method"
                value={value}
                checked={method === value}
                onChange={() => setMethod(value)}
              />
              <Icon size={23} />
              {label}
            </label>
          ))}
        </div>
        <label>
          Simulación de respuesta
          <select
            value={mode}
            onChange={(e) => setMode(e.target.value as SimulationMode)}
          >
            <option value="APPROVE">Aprobar pago</option>
            <option value="REJECT">Rechazar pago</option>
            <option value="AUTO">Resultado automático</option>
          </select>
        </label>
      </fieldset>
      {attempt && !busy && (
        <p className="small muted">
          La solicitud conserva los mismos datos para que puedas reintentar sin
          duplicar el pago.
        </p>
      )}
      <ErrorPanel error={error} />
      {now < retryAt && (
        <p role="status">
          Podrás reintentar en {Math.ceil((retryAt - now) / 1000)} segundos.
        </p>
      )}
      <Button
        className="wide"
        size="lg"
        disabled={busy || expired || now < retryAt}
        onClick={pay}
      >
        {busy
          ? "Procesando pago…"
          : attempt
            ? "Reintentar el mismo pago"
            : `Pagar ${money(booking.total_amount_cents)}`}
      </Button>
    </section>
  );
}
