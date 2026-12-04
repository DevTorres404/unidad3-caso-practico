"use client";
import Link from "next/link";
import { ArrowUpRight, Ticket } from "lucide-react";
import { useResource, useSession } from "@/lib/hooks";
import type { Booking, Envelope, TicketEvent } from "@/lib/models";
import { dateTime, money, statusLabels } from "@/lib/rules";
import { OrganizerBadge } from "@/components/event-card";
import { Empty, ErrorPanel, Loading } from "@/components/feedback";

function BookingName({
  eventId,
  tenantSlug,
  fallbackTitle,
}: {
  eventId: string;
  tenantSlug: string | null;
  fallbackTitle?: string;
}) {
  const event = useResource<Envelope<TicketEvent>>(
    fallbackTitle ? null : `/events/${eventId}`,
    false,
    0,
    { tenantSlug },
  );
  return <>{fallbackTitle || event.data?.data.title || "Evento reservado"}</>;
}

export function BookingHistory() {
  const session = useSession();
  const resource = useResource<Envelope<Booking[]>>(
    session ? `/users/${session.user.id}/bookings` : null,
    true,
  );
  const catalogHref = "/";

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
          const bookingHref = `/reservas/${booking.id}`;
          const ticketsHref = `/reservas/${booking.id}/entradas`;
          const bookingTenantSlug =
            booking.tenant?.slug ?? booking.tenant_slug ?? null;
          const organizerName = booking.tenant?.name ?? booking.tenant_name;
          const organizerColor =
            booking.tenant?.branding?.accent_color ??
            booking.tenant?.branding?.primary_color ??
            null;
          const isTenantSuspended = booking.tenant?.status === "SUSPENDED";

          return (
            <article className="booking-list-item" key={booking.id}>
              <div className="booking-icon">
                <Ticket size={27} />
              </div>
              <div>
                <div className="booking-list-meta">
                  <span
                    className={`status status-${booking.status.toLowerCase()}`}
                  >
                    {statusLabels[booking.status]}
                  </span>
                  <OrganizerBadge name={organizerName} color={organizerColor} />
                </div>
                <h2>
                  <BookingName
                    eventId={booking.event_id}
                    tenantSlug={bookingTenantSlug}
                    fallbackTitle={booking.event_title ?? booking.event?.title}
                  />
                </h2>
                <p className="muted small">
                  {booking.items.length} asientos · Reservado el{" "}
                  {dateTime(booking.created_at)}
                  {isTenantSuspended
                    ? " · Organizador suspendido temporalmente"
                    : ""}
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
