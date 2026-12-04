"use client";
import Link from "next/link";
import { ArrowUpRight, Ticket } from "lucide-react";
import { useResource, useSession } from "@/lib/hooks";
import type { Booking, Envelope, TicketEvent } from "@/lib/models";
import { dateTime, money, statusLabels } from "@/lib/rules";
import { tenantPath } from "@/lib/tenant";
import { useTenant } from "@/components/tenant-provider";
import { Empty, ErrorPanel, Loading } from "@/components/feedback";

function BookingName({
  eventId,
  tenantSlug,
}: {
  eventId: string;
  tenantSlug: string | null;
}) {
  const event = useResource<Envelope<TicketEvent>>(
    `/events/${eventId}`,
    false,
    0,
    { tenantSlug },
  );
  return <>{event.data?.data.title || "Evento reservado"}</>;
}

export function BookingHistory() {
  const { tenantSlug } = useTenant();
  const session = useSession(tenantSlug);
  const resource = useResource<Envelope<Booking[]>>(
    session ? `/users/${session.user.id}/bookings` : null,
    true,
    0,
    { tenantSlug },
  );
  const catalogHref = tenantSlug ? tenantPath(tenantSlug) : "/";

  return (
    <main className="container page-section">
      <div className="section-heading">
        <div>
          <span className="eyebrow">TUS PRÓXIMOS RECUERDOS</span>
          <h1>Mis reservas</h1>
        </div>
        <Link className="button-link secondary" href={catalogHref}>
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
          <Link href={catalogHref}>Ver la cartelera</Link>
        </Empty>
      )}
      <div className="booking-list">
        {resource.data?.data.map((booking) => {
          const bookingHref = tenantSlug
            ? tenantPath(tenantSlug, `reservas/${booking.id}`)
            : `/reservas/${booking.id}`;
          const ticketsHref = tenantSlug
            ? tenantPath(tenantSlug, `reservas/${booking.id}/entradas`)
            : `/reservas/${booking.id}/entradas`;

          return (
            <article className="booking-list-item" key={booking.id}>
              <div className="booking-icon">
                <Ticket size={27} />
              </div>
              <div>
                <span
                  className={`status status-${booking.status.toLowerCase()}`}
                >
                  {statusLabels[booking.status]}
                </span>
                <h2>
                  <BookingName
                    eventId={booking.event_id}
                    tenantSlug={tenantSlug}
                  />
                </h2>
                <p className="muted small">
                  {booking.items.length} asientos · Reservado el{" "}
                  {dateTime(booking.created_at)}
                </p>
              </div>
              <strong>{money(booking.total_amount_cents)}</strong>
              <Link
                className="button-link secondary"
                href={booking.status === "CONFIRMED" ? ticketsHref : bookingHref}
              >
                {booking.status === "CONFIRMED"
                  ? "Ver entradas"
                  : booking.status === "PENDING"
                    ? "Continuar"
                    : "Ver detalle"}
                <ArrowUpRight size={17} />
              </Link>
            </article>
          );
        })}
      </div>
    </main>
  );
}
