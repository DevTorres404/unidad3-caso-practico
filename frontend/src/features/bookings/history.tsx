"use client";
import Link from "next/link";
import { ArrowUpRight, Ticket } from "lucide-react";
import { useResource, useSession } from "@/lib/hooks";
import type { Booking, Envelope, TicketEvent } from "@/lib/models";
import { dateTime, money, statusLabels } from "@/lib/rules";
import { Empty, ErrorPanel, Loading } from "@/components/feedback";
function BookingName({ eventId }: { eventId: string }) {
  const event = useResource<Envelope<TicketEvent>>(`/events/${eventId}`);
  return <>{event.data?.data.title || "Evento reservado"}</>;
}
export function BookingHistory() {
  const session = useSession();
  const resource = useResource<Envelope<Booking[]>>(
    session ? `/users/${session.user.id}/bookings` : null,
    true,
  );
  return (
    <main className="container page-section">
      <div className="section-heading">
        <div>
          <span className="eyebrow">TUS PRÓXIMOS RECUERDOS</span>
          <h1>Mis reservas</h1>
        </div>
        <Link className="button-link secondary" href="/">
          Explorar eventos
          <ArrowUpRight size={17} />
        </Link>
      </div>
      <ErrorPanel error={resource.error} retry={resource.refresh} />
      {resource.loading && <Loading />}
      {resource.data?.data.length === 0 && (
        <Empty title="Tu próxima experiencia te espera">
          <p>
            Cuando reserves un evento, podrás encontrar aquí tus asientos y
            entradas.
          </p>
          <Link href="/">Ver la cartelera</Link>
        </Empty>
      )}
      <div className="booking-list">
        {resource.data?.data.map((booking) => (
          <article className="booking-list-item" key={booking.id}>
            <div className="booking-icon">
              <Ticket size={27} />
            </div>
            <div>
              <span className={`status status-${booking.status.toLowerCase()}`}>
                {statusLabels[booking.status]}
              </span>
              <h2>
                <BookingName eventId={booking.event_id} />
              </h2>
              <p className="muted small">
                {booking.items.length} asientos · Reservado el{" "}
                {dateTime(booking.created_at)}
              </p>
            </div>
            <strong>{money(booking.total_amount_cents)}</strong>
            <Link
              className="button-link secondary"
              href={
                booking.status === "CONFIRMED"
                  ? `/reservas/${booking.id}/entradas`
                  : `/reservas/${booking.id}`
              }
            >
              {booking.status === "CONFIRMED"
                ? "Ver entradas"
                : booking.status === "PENDING"
                  ? "Continuar"
                  : "Ver detalle"}
              <ArrowUpRight size={17} />
            </Link>
          </article>
        ))}
      </div>
    </main>
  );
}
