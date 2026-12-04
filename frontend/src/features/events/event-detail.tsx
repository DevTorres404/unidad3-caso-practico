"use client";
import { useRef, useState } from "react";
import Link from "next/link";
import { useParams, useRouter, useSearchParams } from "next/navigation";
import {
  ArrowLeft,
  CalendarDays,
  MapPin,
  RefreshCw,
  ShieldCheck,
  ArrowRight,
} from "lucide-react";
import { useResource, useSession } from "@/lib/hooks";
import { api, ApiError } from "@/lib/api";
import {
  bookingIntent,
  bookingIntentKey,
  intentStorage,
} from "@/lib/intents";
import { tenantPath } from "@/lib/tenant";
import type {
  Availability,
  Booking,
  Envelope,
  Seat,
  TicketEvent,
} from "@/lib/models";
import {
  categories,
  dateTime,
  eligible,
  MAX_SEATS,
  money,
  reconcileSelection,
  selectionTotal,
} from "@/lib/rules";
import { useTenant } from "@/components/tenant-provider";
import { EventArtwork } from "@/components/event-card";
import { Empty, ErrorPanel, Loading } from "@/components/feedback";
import { SeatMap } from "@/components/seat-map";
import { Button } from "@/components/ui/button";

export function EventDetail() {
  const { id } = useParams<{ id: string }>();
  return <Detail key={id} id={id} />;
}

function Detail({ id }: { id: string }) {
  const { tenantSlug } = useTenant();
  const event = useResource<Envelope<TicketEvent>>(`/events/${id}`, false, 0, {
    tenantSlug,
  });
  const inventory = useResource<Envelope<Seat[]>>(
    `/events/${id}/seats`,
    false,
    15000,
    { tenantSlug },
  );
  const summary = useResource<Envelope<Availability>>(
    `/events/${id}/availability/summary`,
    false,
    15000,
    { tenantSlug },
  );
  const [selection, setSelection] = useState<{
    inventory?: Seat[];
    ids: string[];
  }>({ ids: [] });
  const [section, setSection] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>();
  const inFlight = useRef(false);
  const session = useSession(tenantSlug);
  const router = useRouter();
  const search = useSearchParams();
  const seats = inventory.data?.data;
  const item = event.data?.data;

  if (seats && selection.inventory !== seats)
    setSelection({
      inventory: seats,
      ids: reconcileSelection(selection.ids, seats),
    });

  const selected = selection.ids;
  const validSelection = reconcileSelection(selected, seats ?? []);
  const currentSection = section || item?.sections?.[0]?.id;
  const sectionSeats =
    seats?.filter((seat) => seat.section_id === currentSection) ?? [];

  const catalogHref = tenantSlug ? tenantPath(tenantSlug) : "/";
  const detailHref = tenantSlug
    ? tenantPath(tenantSlug, `eventos/${id}`)
    : `/eventos/${id}`;
  const loginHref = tenantSlug
    ? tenantPath(tenantSlug, `ingresar?next=${encodeURIComponent(detailHref)}`)
    : `/ingresar?next=${encodeURIComponent(detailHref)}`;
  const isPrivilegedRole =
    session?.user.role === "ADMIN" || session?.user.role === "SUPER_ADMIN";

  function toggle(seat: Seat) {
    if (!eligible(seat) || isPrivilegedRole) return;
    setError(undefined);
    if (validSelection.includes(seat.id))
      setSelection({
        inventory: seats,
        ids: validSelection.filter((sid) => sid !== seat.id),
      });
    else if (validSelection.length < MAX_SEATS)
      setSelection({ inventory: seats, ids: [...validSelection, seat.id] });
    else
      setError(`Puedes seleccionar hasta ${MAX_SEATS} asientos por reserva.`);
  }

  async function reserve() {
    if (inFlight.current || !session || !validSelection.length || isPrivilegedRole)
      return;
    const scopeTenant = session.user.tenant_slug ?? tenantSlug ?? "default";
    inFlight.current = true;
    setBusy(true);
    setError(undefined);
    const intent = bookingIntent(
      scopeTenant,
      session.user.id,
      id,
      validSelection,
    );
    try {
      const result = await api<Envelope<Booking>>("/bookings", {
        method: "POST",
        body: intent.payload,
        authenticated: true,
        tenantSlug,
        idempotencyKey: intent.key,
      });
      intentStorage.removeItem(
        bookingIntentKey(scopeTenant, session.user.id, id),
      );
      router.push(
        tenantSlug
          ? tenantPath(tenantSlug, `reservas/${result.data.id}`)
          : `/reservas/${result.data.id}`,
      );
    } catch (error) {
      setError(error);
      if (error instanceof ApiError && error.status === 409)
        inventory.refresh();
    } finally {
      inFlight.current = false;
      setBusy(false);
    }
  }

  if (event.loading) return <Loading />;
  if (!item)
    return (
      <main className="container page-section">
        <ErrorPanel error={event.error} retry={event.refresh} />
      </main>
    );

  return (
    <main>
      <section className="event-detail-hero">
        <div className="container">
          <Link href={catalogHref} className="back-link">
            <ArrowLeft size={16} />
            Volver a los eventos
          </Link>
          <div className="event-hero-grid">
            <div>
              <span className="category-tag">{categories[item.category]}</span>
              <h1>{item.title}</h1>
              <p>
                <CalendarDays size={18} />
                {dateTime(item.starts_at)}
              </p>
              <p>
                <MapPin size={18} />
                {item.venue_name} · {item.venue_address}
              </p>
            </div>
            <EventArtwork
              category={item.category}
              imageUrl={item.image_url}
              title={item.title}
              large
            />
          </div>
        </div>
      </section>
      <section className="container page-section">
        <div className="detail-columns">
          <div>
            {search.get("reserva") === "expirada" && (
              <div className="notice" role="status">
                Tu reserva expiró. Consulta la disponibilidad y elige tus
                asientos nuevamente.
              </div>
            )}
            <div className="section-heading">
              <div>
                <span className="eyebrow">ENCUENTRA TU LUGAR</span>
                <h2>Elige tus asientos</h2>
              </div>
              <Button
                variant="outline"
                onClick={() => {
                  inventory.refresh();
                  summary.refresh();
                }}
              >
                <RefreshCw size={15} />
                Actualizar
              </Button>
            </div>
            <p className="muted">
              Selecciona entre 1 y {MAX_SEATS} asientos. La selección todavía no
              bloquea tus lugares.
            </p>
            <div className="section-tabs" aria-label="Localidades">
              {item.sections?.map((locality) => (
                <button
                  key={locality.id}
                  type="button"
                  className={currentSection === locality.id ? "active" : ""}
                  aria-pressed={currentSection === locality.id}
                  onClick={() => setSection(locality.id)}
                >
                  <strong>{locality.name}</strong>
                  <span>{money(locality.price_cents)}</span>
                </button>
              ))}
            </div>
            <ErrorPanel error={inventory.error} retry={inventory.refresh} />
            {inventory.loading && <Loading text="Consultando los asientos…" />}
            {summary.data && (
              <p className="small muted">
                {summary.data.data.totals.available} asientos disponibles ·
                Actualización cada 15 segundos
              </p>
            )}
            {item.status !== "PUBLISHED" ||
            summary.data?.data.event_cancelled ? (
              <Empty title="Este evento no admite nuevas reservas" />
            ) : sectionSeats.length ? (
              <SeatMap
                seats={sectionSeats}
                selected={validSelection}
                onToggle={toggle}
                disabled={busy || isPrivilegedRole}
              />
            ) : (
              !inventory.loading &&
              !inventory.error && (
                <Empty title="Todavía no hay asientos en esta localidad" />
              )
            )}
            <section className="about-event">
              <h2>Acerca del evento</h2>
              <p>
                {item.description ||
                  "Consulta la fecha y el recinto antes de reservar."}
              </p>
            </section>
          </div>
          <aside className="booking-summary">
            <span className="eyebrow">TU SELECCIÓN</span>
            <h2>Un paso más cerca.</h2>
            {validSelection.length ? (
              <ul className="selected-seats">
                {seats
                  ?.filter((seat) => validSelection.includes(seat.id))
                  .map((seat) => (
                    <li key={seat.id}>
                      <span>
                        {seat.section_name}
                        <small>
                          Fila {seat.row_label} · Asiento {seat.seat_number}
                        </small>
                      </span>
                      <strong>{money(seat.price_cents)}</strong>
                    </li>
                  ))}
              </ul>
            ) : (
              <p className="muted">
                Elige tus lugares en el mapa para empezar.
              </p>
            )}
            <div className="summary-total">
              <span>Total</span>
              <strong>
                {money(selectionTotal(validSelection, seats ?? []))}
              </strong>
            </div>
            <ErrorPanel error={error} />
            {isPrivilegedRole ? (
              <div className="notice notice-danger" role="status">
                Las cuentas de administrador no pueden realizar compras ni
                reservas de entradas.
              </div>
            ) : session ? (
              <Button
                className="wide"
                size="lg"
                disabled={
                  busy ||
                  !validSelection.length ||
                  Boolean(inventory.error) ||
                  item.status !== "PUBLISHED"
                }
                onClick={reserve}
              >
                {busy ? "Reservando…" : "Reservar mis asientos"}
                <ArrowRight size={17} />
              </Button>
            ) : (
              <Link className="button-link wide" href={loginHref}>
                Inicia sesión para reservar
              </Link>
            )}
            <p className="small muted">
              <ShieldCheck size={15} />
              Al reservar tendrás 10 minutos para completar tu compra.
            </p>
          </aside>
        </div>
      </section>
    </main>
  );
}
