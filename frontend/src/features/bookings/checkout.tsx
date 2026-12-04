"use client";
import { useEffect, useRef, useState } from "react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { ArrowLeft, CheckCircle2, Ticket } from "lucide-react";
import type { Booking, Envelope, TicketEvent } from "@/lib/models";
import { api } from "@/lib/api";
import { useResource } from "@/lib/hooks";
import { money, secondsRemaining, statusLabels } from "@/lib/rules";
import { tenantPath } from "@/lib/tenant";
import { useTenant } from "@/components/tenant-provider";
import { Countdown, useNow } from "@/components/countdown";
import { ErrorPanel, Loading } from "@/components/feedback";
import { Button } from "@/components/ui/button";
import { PaymentForm } from "./payment-form";

export function Checkout() {
  const { id } = useParams<{ id: string }>();
  return <CheckoutContent key={id} id={id} />;
}

function CheckoutContent({ id }: { id: string }) {
  const { tenantSlug } = useTenant();
  const now = useNow();
  const router = useRouter();
  const [pollUntil, setPollUntil] = useState(0);
  const resource = useResource<Envelope<Booking>>(
    `/bookings/${id}`,
    true,
    now < pollUntil ? 2000 : 0,
    { tenantSlug },
  );
  const booking = resource.data?.data;
  const event = useResource<Envelope<TicketEvent>>(
    booking ? `/events/${booking.event_id}` : null,
    false,
    0,
    { tenantSlug },
  );
  const [cancelPrompt, setCancelPrompt] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>();
  const inFlight = useRef(false);
  const redirected = useRef(false);

  const catalogHref = tenantSlug ? tenantPath(tenantSlug) : "/";
  const bookingsHref = tenantSlug
    ? tenantPath(tenantSlug, "reservas")
    : "/mis-reservas";
  const ticketsHref = tenantSlug
    ? tenantPath(tenantSlug, `reservas/${id}/entradas`)
    : `/reservas/${id}/entradas`;

  useEffect(() => {
    if (
      booking &&
      (booking.status === "EXPIRED" ||
        (booking.status === "PENDING" &&
          secondsRemaining(booking.expires_at, now) === 0)) &&
      !redirected.current
    ) {
      redirected.current = true;
      const target = tenantSlug
        ? tenantPath(tenantSlug, `eventos/${booking.event_id}?reserva=expirada`)
        : `/eventos/${booking.event_id}?reserva=expirada`;
      router.replace(target);
    }
  }, [booking, now, router, tenantSlug]);

  async function cancel() {
    if (inFlight.current) return;
    inFlight.current = true;
    setBusy(true);
    setError(undefined);
    try {
      await api(`/bookings/${id}/cancel`, {
        method: "POST",
        authenticated: true,
        tenantSlug,
      });
      setCancelPrompt(false);
      resource.refresh();
    } catch (error) {
      setError(error);
      resource.refresh();
    } finally {
      inFlight.current = false;
      setBusy(false);
    }
  }

  if (resource.loading) return <Loading text="Recuperando tu reserva…" />;
  if (!booking)
    return (
      <main className="container page-section">
        <ErrorPanel error={resource.error} retry={resource.refresh} />
      </main>
    );

  return (
    <main className="container page-section">
      <Link className="back-link" href={bookingsHref}>
        <ArrowLeft size={16} />
        Mis reservas
      </Link>
      <div className="checkout-heading">
        <div>
          <span className="eyebrow">TU PRÓXIMA EXPERIENCIA</span>
          <h1>{event.data?.data.title || "Tu reserva"}</h1>
          <span className={`status status-${booking.status.toLowerCase()}`}>
            {statusLabels[booking.status]}
          </span>
        </div>
        {booking.status === "PENDING" && (
          <Countdown expiresAt={booking.expires_at} />
        )}
      </div>
      <ErrorPanel error={resource.error} retry={resource.refresh} />
      <div className="detail-columns">
        <div>
          {booking.status === "PENDING" && (
            <PaymentForm
              booking={booking}
              onProcessed={() => {
                setPollUntil(Date.now() + 60000);
                resource.refresh();
              }}
            />
          )}
          {booking.status === "CONFIRMED" && (
            <section className="confirmation-panel">
              <CheckCircle2 size={48} />
              <h2>Tu lugar está confirmado.</h2>
              <p>
                Todo está listo. Guarda tus entradas y prepárate para vivirlo.
              </p>
              <Link className="button-link" href={ticketsHref}>
                <Ticket size={18} />
                Ver mis entradas
              </Link>
            </section>
          )}
          {booking.status === "CANCELLED" && (
            <section className="form-card">
              <h2>Esta reserva fue cancelada</h2>
              <p>
                {booking.cancellation_reason === "PAYMENT_REJECTED"
                  ? "El pago fue rechazado. Los asientos se liberarán para una nueva reserva."
                  : booking.cancellation_reason === "EVENT_CANCELLED"
                    ? "El organizador canceló el evento. Las entradas quedaron anuladas."
                    : "Puedes volver al catálogo para encontrar otro evento."}
              </p>
              <Link className="button-link" href={catalogHref}>
                Explorar eventos
              </Link>
            </section>
          )}
          {pollUntil > 0 &&
            now >= pollUntil &&
            booking.status === "PENDING" && (
              <div className="notice" role="status">
                <p>
                  La confirmación está tardando más de lo esperado. No vuelvas a
                  pagar. Puedes consultar de nuevo o regresar a Mis reservas.
                </p>
                <Button
                  variant="outline"
                  onClick={() => {
                    setPollUntil(Date.now() + 30000);
                    resource.refresh();
                  }}
                >
                  Consultar estado
                </Button>
              </div>
            )}
        </div>
        <aside className="booking-summary">
          <span className="eyebrow">DETALLE DE LA RESERVA</span>
          <h2>Tus asientos</h2>
          <ul className="selected-seats">
            {booking.items.map((item) => (
              <li key={item.id}>
                <span>
                  {item.section_name}
                  <small>
                    Fila {item.row_label} · Asiento {item.seat_number}
                  </small>
                </span>
                <strong>{money(item.unit_price_cents)}</strong>
              </li>
            ))}
          </ul>
          <div className="summary-total">
            <span>Total</span>
            <strong>{money(booking.total_amount_cents)}</strong>
          </div>
          <ErrorPanel error={error} />
          {booking.status === "PENDING" && (
            <div>
              {cancelPrompt ? (
                <div
                  className="notice notice-danger"
                  role="group"
                  aria-label="Confirmar cancelación"
                >
                  <p>¿Cancelar la reserva y liberar tus asientos?</p>
                  <div className="inline-actions">
                    <Button
                      variant="destructive"
                      disabled={busy}
                      onClick={cancel}
                    >
                      Sí, cancelar
                    </Button>
                    <Button
                      variant="outline"
                      onClick={() => setCancelPrompt(false)}
                    >
                      Conservar
                    </Button>
                  </div>
                </div>
              ) : (
                <Button
                  className="wide"
                  variant="ghost"
                  onClick={() => setCancelPrompt(true)}
                >
                  Cancelar reserva
                </Button>
              )}
            </div>
          )}
        </aside>
      </div>
    </main>
  );
}
