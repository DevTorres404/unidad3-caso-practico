"use client";
import { useState, type FormEvent } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Plus, ArrowUpRight, Search } from "lucide-react";
import { useResource, useSession } from "@/lib/hooks";
import { rememberManagedEvent, useManagedEvents } from "@/lib/admin";
import type { Envelope, Page, TicketEvent } from "@/lib/models";
import { categories, dateTime, statusLabels } from "@/lib/rules";
import { tenantPath } from "@/lib/tenant";
import { useTenant } from "@/components/tenant-provider";
import { Empty, ErrorPanel, Loading } from "@/components/feedback";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";

function EventRow({ event }: { event: TicketEvent }) {
  const { tenantSlug } = useTenant();
  const detailHref = tenantSlug
    ? tenantPath(tenantSlug, `admin/eventos/${event.id}`)
    : `/admin/eventos/${event.id}`;

  return (
    <tr>
      <td>
        <strong>{event.title}</strong>
        <small>{event.venue_name}</small>
      </td>
      <td>{categories[event.category]}</td>
      <td>{dateTime(event.starts_at)}</td>
      <td>
        <span className={`status status-${event.status.toLowerCase()}`}>
          {statusLabels[event.status]}
        </span>
      </td>
      <td>
        <Link href={detailHref} aria-label={`Administrar ${event.title}`}>
          Administrar
          <ArrowUpRight className="inline" size={13} />
        </Link>
      </td>
    </tr>
  );
}

export function EventsTable({ events }: { events: TicketEvent[] }) {
  if (!events.length) return <Empty title="No hay eventos para mostrar" />;
  return (
    <div className="admin-table-wrap">
      <table className="admin-table">
        <thead>
          <tr>
            <th>Evento</th>
            <th>Categoría</th>
            <th>Fecha y hora</th>
            <th>Estado</th>
            <th>
              <span className="sr-only">Acciones</span>
            </th>
          </tr>
        </thead>
        <tbody>
          {events.map((event) => (
            <EventRow key={event.id} event={event} />
          ))}
        </tbody>
      </table>
    </div>
  );
}

function SavedEvent({ id }: { id: string }) {
  const { tenantSlug } = useTenant();
  const resource = useResource<Envelope<TicketEvent>>(`/events/${id}`, true, 0, {
    tenantSlug,
  });
  if (resource.error)
    return (
      <div className="p-4">
        <ErrorPanel error={resource.error} retry={resource.refresh} />
      </div>
    );
  return resource.data ? (
    <EventsTable events={[resource.data.data]} />
  ) : (
    <Loading />
  );
}

export function AdminEvents() {
  const { tenantSlug } = useTenant();
  const [page, setPage] = useState(1);
  const [query, setQuery] = useState("");
  const [search, setSearch] = useState("");
  const [tab, setTab] = useState("published");
  const [eventId, setEventId] = useState("");
  const session = useSession(tenantSlug);
  const router = useRouter();
  const ids = useManagedEvents(session?.user.id ?? "", tenantSlug);
  const resource = useResource<Page<TicketEvent>>(
    `/events?page=${page}&q=${encodeURIComponent(search)}`,
    false,
    0,
    { tenantSlug },
  );

  const newEventHref = tenantSlug
    ? tenantPath(tenantSlug, "admin/eventos/nuevo")
    : "/admin/eventos/nuevo";

  function open(event: FormEvent) {
    event.preventDefault();
    if (!/^[0-9a-f-]{36}$/i.test(eventId)) return;
    rememberManagedEvent(session!.user.id, eventId, tenantSlug);
    router.push(
      tenantSlug
        ? tenantPath(tenantSlug, `admin/eventos/${eventId}`)
        : `/admin/eventos/${eventId}`,
    );
  }

  return (
    <>
      <div className="section-heading">
        <div>
          <h1>Eventos</h1>
          <p className="muted">
            Gestiona la información, las localidades y los boletos vendidos.
          </p>
        </div>
        <Link className="button-link" href={newEventHref}>
          <Plus size={16} />
          Crear evento
        </Link>
      </div>
      <div className="admin-tabs" aria-label="Origen de eventos">
        <button
          type="button"
          className={tab === "published" ? "active" : ""}
          onClick={() => setTab("published")}
        >
          Publicados
        </button>
        <button
          type="button"
          className={tab === "saved" ? "active" : ""}
          onClick={() => setTab("saved")}
        >
          Guardados en este navegador
        </button>
      </div>
      {tab === "published" ? (
        <>
          <form
            className="admin-toolbar"
            onSubmit={(e) => {
              e.preventDefault();
              setSearch(query.trim());
              setPage(1);
            }}
          >
            <input
              type="search"
              aria-label="Buscar eventos"
              placeholder="Buscar por evento o recinto…"
              value={query}
              onChange={(e) => setQuery(e.target.value)}
            />
            <Button variant="outline" type="submit">
              <Search size={15} />
              Buscar
            </Button>
          </form>
          <Card className="gap-0 py-0">
            <ErrorPanel error={resource.error} retry={resource.refresh} />
            {resource.loading && <Loading />}
            {resource.data && <EventsTable events={resource.data.data} />}
          </Card>
          {resource.data && resource.data.meta.last_page > 1 && (
            <div className="pagination">
              <Button
                variant="outline"
                disabled={page === 1}
                onClick={() => setPage(page - 1)}
              >
                Anterior
              </Button>
              <span>
                {page} / {resource.data.meta.last_page}
              </span>
              <Button
                variant="outline"
                disabled={page >= resource.data.meta.last_page}
                onClick={() => setPage(page + 1)}
              >
                Siguiente
              </Button>
            </div>
          )}
        </>
      ) : (
        <>
          <p className="muted small mb-5">
            Incluye los eventos creados o abiertos desde este navegador, con sus
            estados actuales. Los borradores no aparecen en el catálogo público.
          </p>
          <Card className="gap-0 py-0">
            {ids.length ? (
              ids.map((id) => <SavedEvent key={id} id={id} />)
            ) : (
              <Empty title="Todavía no has guardado eventos" />
            )}
          </Card>
        </>
      )}
      <form className="admin-toolbar mt-8" onSubmit={open}>
        <label>
          Abrir un evento por identificador
          <input
            value={eventId}
            onChange={(e) => setEventId(e.target.value.trim())}
            placeholder="Identificador del evento"
            pattern="[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}"
            required
          />
        </label>
        <Button type="submit" variant="outline">
          Abrir evento
          <ArrowUpRight size={14} />
        </Button>
      </form>
    </>
  );
}
