"use client";
import Image from "next/image";
import Link from "next/link";
import { useParams } from "next/navigation";
import { Printer, ArrowLeft, CheckCircle2 } from "lucide-react";
import { useResource } from "@/lib/hooks";
import type { Booking, Envelope, Ticket, TicketEvent } from "@/lib/models";
import { dateTime } from "@/lib/rules";
import { tenantPath } from "@/lib/tenant";
import { useTenant } from "@/components/tenant-provider";
import { Empty, ErrorPanel, Loading } from "@/components/feedback";
import { Button } from "@/components/ui/button";

export function Tickets() {
  const { id } = useParams<{ id: string }>();
  const { tenantSlug } = useTenant();
  const booking = useResource<Envelope<Booking>>(`/bookings/${id}`, true, 0, {
    tenantSlug,
  });
  const item = booking.data?.data;
  const tickets = useResource<{ booking_id: string; tickets: Ticket[] }>(
    item?.status === "CONFIRMED" ? `/bookings/${id}/tickets` : null,
    true,
    0,
    { tenantSlug },
  );
  const event = useResource<Envelope<TicketEvent>>(
    item ? `/events/${item.event_id}` : null,
    false,
    0,
    { tenantSlug },
  );

  const bookingsHref = tenantSlug
    ? tenantPath(tenantSlug, "reservas")
    : "/mis-reservas";
  const bookingDetailHref = tenantSlug
    ? tenantPath(tenantSlug, `reservas/${id}`)
    : `/reservas/${id}`;

  if (booking.loading) return <Loading />;
  return (
    <main className="container page-section">
      <Link className="back-link" href={bookingsHref}>
        <ArrowLeft size={16} />
        Mis reservas
      </Link>
      <div className="section-heading">
        <div>
          <span className="eyebrow">
            <CheckCircle2 size={16} />
            TODO LISTO
          </span>
          <h1>Tus entradas</h1>
          <p className="muted">{event.data?.data.title}</p>
        </div>
        {item?.status === "CONFIRMED" && (
          <Button variant="outline" onClick={() => window.print()}>
            <Printer size={16} />
            Imprimir entradas
          </Button>
        )}
      </div>
      <ErrorPanel
        error={booking.error || tickets.error}
        retry={() => {
          booking.refresh();
          tickets.refresh();
        }}
      />
      {item && item.status !== "CONFIRMED" && (
        <Empty title="Esta reserva todavía no tiene entradas disponibles">
          <Link href={bookingDetailHref}>Ver estado de la reserva</Link>
        </Empty>
      )}
      {tickets.loading && <Loading text="Preparando tus entradas…" />}
      <div className="tickets-grid">
        {tickets.data?.tickets.map((ticket) => {
          const qr = ticket.qr_svg_data_uri.startsWith(
            "data:image/svg+xml;base64,",
          )
            ? ticket.qr_svg_data_uri
            : null;
          return (
            <article
              className={`digital-ticket ${ticket.status === "VOIDED" ? "voided" : ""}`}
              key={ticket.id}
            >
              <div className="ticket-event">
                <span className="eyebrow">BUTACA · ENTRADA DIGITAL</span>
                <h2>{event.data?.data.title || "Entrada para evento"}</h2>
                {event.data && (
                  <p>
                    {dateTime(event.data.data.starts_at)}
                    <br />
                    {event.data.data.venue_name}
                  </p>
                )}
              </div>
              <div className="ticket-seat">
                <div>
                  <span>LOCALIDAD</span>
                  <strong>{ticket.section_name}</strong>
                </div>
                <div>
                  <span>FILA</span>
                  <strong>{ticket.row_label}</strong>
                </div>
                <div>
                  <span>ASIENTO</span>
                  <strong>{ticket.seat_number}</strong>
                </div>
              </div>
              <div className="ticket-qr">
                {qr ? (
                  <Image
                    src={qr}
                    width={180}
                    height={180}
                    alt={`Código QR de la entrada ${ticket.ticket_code}`}
                    unoptimized
                  />
                ) : (
                  <p role="alert">
                    No se pudo cargar el QR. Vuelve a consultar tus entradas.
                  </p>
                )}
                <code>{ticket.ticket_code}</code>
                <span
                  className={`status ${ticket.status === "VOIDED" ? "status-cancelled" : "status-confirmed"}`}
                >
                  {ticket.status === "VOIDED"
                    ? "Entrada anulada"
                    : "Entrada emitida"}
                </span>
                {qr && ticket.status === "ISSUED" && (
                  <a href={qr} download={`${ticket.ticket_code}.svg`}>
                    Guardar código QR
                  </a>
                )}
              </div>
            </article>
          );
        })}
      </div>
    </main>
  );
}
