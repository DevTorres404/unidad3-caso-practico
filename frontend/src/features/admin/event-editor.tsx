"use client";
import { useMemo, useRef, useState, type FormEvent } from "react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { ArrowLeft, Save, Trash2, Send } from "lucide-react";
import { api, cancelEvent, createEvent, updateEvent } from "@/lib/api";
import { useResource, useSession } from "@/lib/hooks";
import { rememberManagedEvent, toLocalInput, toUtc } from "@/lib/admin";
import { categories, nextEventStates, statusLabels } from "@/lib/rules";
import type {
  Category,
  Envelope,
  EventStatus,
  Organizer,
  Page,
  TicketEvent,
} from "@/lib/models";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from "@/components/ui/dialog";
import { ErrorPanel, Loading } from "@/components/feedback";
import { SectionManager } from "./sections";
import { EventSoldTicketsTab } from "./event-sold-tickets";

const coverPresets = [
  { label: "Rock Sinfónico", url: "/images/events/rock-sinfonico.jpg" },
  { label: "Festival Electrónico", url: "/images/events/electro-pulse.jpg" },
  { label: "Festival Indie Latino", url: "/images/events/noche-indie-latina.jpg" },
  { label: "Gala Ópera & Ballet", url: "/images/events/gala-opera-sinfonica.jpg" },
  { label: "Fútbol Estadio", url: "/images/events/copa-continental.jpg" },
  { label: "Tenis Nocturno", url: "/images/events/abierto-tenis-nocturno.jpg" },
  { label: "Baloncesto Arena", url: "/images/events/gran-premio-baloncesto.jpg" },
  { label: "Fight Night / MMA", url: "/images/events/noche-artes-marciales.jpg" },
  { label: "Drift & Motores", url: "/images/events/circuito-automovilismo.jpg" },
  { label: "Teatro / Circo", url: "/images/events/circo-solis.jpg" },
  { label: "Stand-Up / Comedia", url: "/images/events/standup-comedia.jpg" },
  { label: "Club Stand-Up", url: "/images/events/festival-comedia-standup.jpg" },
];

export function EventEditor() {
  const session = useSession();
  const tenantSlug = session?.user.tenant_slug ?? null;
  const params = useParams<{ id?: string }>();
  const id = params.id;
  const resource = useResource<Envelope<TicketEvent>>(
    id && session ? `/events/${id}` : null,
    true,
    0,
    { tenantSlug },
  );
  if (id && resource.loading) return <Loading />;
  if (id && !resource.data)
    return <ErrorPanel error={resource.error} retry={resource.refresh} />;
  return <Editor key={id ?? "new"} initial={resource.data?.data} />;
}

function Editor({ initial }: { initial?: TicketEvent }) {
  const session = useSession();
  const tenantSlug = session?.user.tenant_slug ?? null;
  const router = useRouter();
  const [current, setCurrent] = useState(initial);
  const [tab, setTab] = useState<"details" | "tickets">("details");
  const [fields, setFields] = useState({
    title: initial?.title ?? "",
    description: initial?.description ?? "",
    image_url: initial?.image_url ?? "",
    category: initial?.category ?? ("CONCERT" as Category),
    organizer_id: initial?.organizer_id ?? "",
    venue_name: initial?.venue_name ?? "",
    venue_address: initial?.venue_address ?? "",
    starts_at: initial ? toLocalInput(initial.starts_at) : "",
    ends_at: initial ? toLocalInput(initial.ends_at) : "",
    status: initial?.status ?? ("DRAFT" as EventStatus),
  });
  const [error, setError] = useState<unknown>();
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState("");
  const [remove, setRemove] = useState(false);
  const [cancelPublication, setCancelPublication] = useState(false);
  const submitting = useRef(false);

  const organizersResource = useResource<Envelope<Organizer[]>>(
    !initial && session ? "/organizers" : null,
    true,
    0,
    { tenantSlug },
  );
  const catalog = useResource<Page<TicketEvent>>(
    !initial && session ? "/events?page=1" : null,
    false,
    0,
    { tenantSlug },
  );
  const organizers = useMemo(() => {
    const direct = Array.isArray(organizersResource.data?.data)
      ? organizersResource.data.data
      : [];
    if (direct.length > 0) {
      return direct;
    }
    const fromCatalog = Array.isArray(catalog.data?.data)
      ? catalog.data.data
      : [];
    return [
      ...new Map(
        fromCatalog
          .filter((item) => item.organizer)
          .map((item) => [item.organizer_id, item.organizer!]),
      ).values(),
    ];
  }, [organizersResource.data, catalog.data]);
  const selectedOrganizerId = fields.organizer_id || organizers[0]?.id || "";

  const terminal =
    current?.status === "CANCELLED" || current?.status === "COMPLETED";

  const eventsHref = "/admin/eventos";

  function update<K extends keyof typeof fields>(
    key: K,
    value: (typeof fields)[K],
  ) {
    setFields((previous) => ({ ...previous, [key]: value }));
    setNotice("");
  }

  async function persist(statusOverride?: EventStatus) {
    if (submitting.current) return;
    submitting.current = true;
    setBusy(true);
    setError(undefined);
    setNotice("");
    try {
      const start = toUtc(fields.starts_at);
      const end = toUtc(fields.ends_at);
      if (Date.parse(end) <= Date.parse(start))
        throw new Error(
          "La fecha de finalización debe ser posterior al inicio.",
        );
      const nextStatus = statusOverride ?? fields.status;
      const body = {
        ...fields,
        organizer_id: current ? fields.organizer_id : selectedOrganizerId,
        status: nextStatus,
        title: fields.title.trim(),
        image_url: fields.image_url.trim() || null,
        venue_name: fields.venue_name.trim(),
        venue_address: fields.venue_address.trim(),
        starts_at: start,
        ends_at: end,
      };
      if (!body.title || !body.venue_name || !body.venue_address)
        throw new Error(
          "Completa el nombre del evento y los datos del recinto.",
        );
      if (!current && !body.organizer_id)
        throw new Error("Selecciona un organizador para el evento.");
      const result = current
        ? await updateEvent(current.id, body, tenantSlug)
        : await createEvent(body, tenantSlug);
      setCurrent(result.data);
      setFields((previous) => ({ ...previous, status: result.data.status }));
      setCancelPublication(false);
      rememberManagedEvent(session!.user.id, result.data.id, tenantSlug);
      setNotice(
        statusOverride === "PUBLISHED"
          ? "Evento publicado. Los puestos ya están disponibles en el catálogo público."
          : current
            ? "Los cambios se guardaron correctamente."
            : "Evento creado. Ahora agrega al menos una localidad para publicarlo.",
      );
      if (!current) {
        router.replace(`/admin/eventos/${result.data.id}`);
      }
    } catch (error) {
      setError(error);
    } finally {
      setBusy(false);
      submitting.current = false;
    }
  }

  function submit(e: FormEvent) {
    e.preventDefault();
    if (current?.status !== "CANCELLED" && fields.status === "CANCELLED")
      setCancelPublication(true);
    else void persist();
  }

  async function discard() {
    if (!current || submitting.current) return;
    submitting.current = true;
    setBusy(true);
    setError(undefined);
    try {
      await cancelEvent(current.id, tenantSlug);
      setRemove(false);
      setCurrent({ ...current, status: "CANCELLED" });
      setFields((previous) => ({ ...previous, status: "CANCELLED" }));
      setNotice("El evento quedó cancelado.");
    } catch (error) {
      setError(error);
    } finally {
      setBusy(false);
      submitting.current = false;
    }
  }

  async function refreshEvent() {
    if (current) {
      const result = await api<Envelope<TicketEvent>>(`/events/${current.id}`, {
        authenticated: true,
        tenantSlug,
      });
      setCurrent(result.data);
    }
  }

  return (
    <>
      <Link className="back-link" href={eventsHref}>
        <ArrowLeft size={15} />
        Todos los eventos
      </Link>
      <div className="section-heading">
        <div>
          <h1>{current ? current.title : "Crear evento"}</h1>
          <p className="muted">
            Información, localidades y boletos · Fechas en hora de Ecuador
          </p>
        </div>
        {current && (
          <div style={{ display: "flex", alignItems: "center", gap: "10px" }}>
            <span className={`status status-${current.status.toLowerCase()}`}>
              {statusLabels[current.status]}
            </span>
            {current.status === "DRAFT" && Boolean(current.sections?.length) && (
              <Button
                type="button"
                disabled={busy}
                onClick={() => void persist("PUBLISHED")}
              >
                <Send size={15} />
                {busy ? "Publicando…" : "Publicar evento"}
              </Button>
            )}
          </div>
        )}
      </div>

      {current && (
        <div className="admin-tabs" aria-label="Secciones del evento">
          <button
            type="button"
            className={tab === "details" ? "active" : ""}
            onClick={() => setTab("details")}
          >
            Información y localidades
          </button>
          <button
            type="button"
            className={tab === "tickets" ? "active" : ""}
            onClick={() => setTab("tickets")}
          >
            Boletos vendidos
          </button>
        </div>
      )}

      {tab === "tickets" && current ? (
        <EventSoldTicketsTab eventId={current.id} />
      ) : (
        <>
          {notice && (
            <div className="notice" role="status">
              {notice}
            </div>
          )}
          <ErrorPanel error={error} />
          <div className="editor-grid">
            <Card className="admin-form-card">
              <h2>Información del evento</h2>
              <form onSubmit={submit}>
                <fieldset disabled={busy || terminal}>
                  <div className="form-grid">
                    <label className="span-2">
                      Nombre del evento
                      <input
                        value={fields.title}
                        onChange={(e) => update("title", e.target.value)}
                        required
                        maxLength={200}
                      />
                    </label>
                    <div className="span-2">
                      <label htmlFor="event-image-url">
                        Imagen de portada (URL o galería local)
                      </label>
                      <input
                        id="event-image-url"
                        value={fields.image_url}
                        placeholder="/images/events/rock-sinfonico.jpg o https://..."
                        onChange={(e) => update("image_url", e.target.value)}
                        maxLength={500}
                      />
                      <div
                        style={{
                          display: "flex",
                          flexWrap: "wrap",
                          gap: "6px",
                          marginTop: "8px",
                        }}
                      >
                        {coverPresets.map((preset) => (
                          <button
                            key={preset.url}
                            type="button"
                            onClick={() => update("image_url", preset.url)}
                            style={{
                              fontSize: "0.75rem",
                              padding: "4px 10px",
                              borderRadius: "999px",
                              border:
                                fields.image_url === preset.url
                                  ? "1px solid var(--primary)"
                                  : "1px solid var(--border)",
                              background:
                                fields.image_url === preset.url
                                  ? "var(--secondary)"
                                  : "var(--card)",
                              color:
                                fields.image_url === preset.url
                                  ? "var(--primary)"
                                  : "var(--muted-foreground)",
                            }}
                          >
                            {preset.label}
                          </button>
                        ))}
                      </div>
                    </div>
                    <label>
                      Categoría
                      <select
                        value={fields.category}
                        onChange={(e) =>
                          update("category", e.target.value as Category)
                        }
                      >
                        {Object.entries(categories).map(([key, label]) => (
                          <option key={key} value={key}>
                            {label}
                          </option>
                        ))}
                      </select>
                    </label>
                    <label>
                      Estado
                      <select
                        value={fields.status}
                        onChange={(e) =>
                          update("status", e.target.value as EventStatus)
                        }
                        disabled={!current}
                      >
                        {nextEventStates(current?.status ?? "DRAFT").map(
                          (value) => (
                            <option
                              key={value}
                              value={value}
                              disabled={
                                value === "PUBLISHED" &&
                                !current?.sections?.length
                              }
                            >
                              {statusLabels[value]}
                            </option>
                          ),
                        )}
                      </select>
                    </label>
                    {!current && (
                      <div className="span-2">
                        <label htmlFor="organizer-id">Organizador</label>
                        <select
                          id="organizer-id"
                          aria-describedby="organizer-help"
                          value={selectedOrganizerId}
                          onChange={(e) =>
                            update("organizer_id", e.target.value)
                          }
                          required
                        >
                          {organizers.length === 0 ? (
                            <option value="">
                              {organizersResource.loading || catalog.loading
                                ? "Cargando organizadores…"
                                : "No hay organizadores disponibles"}
                            </option>
                          ) : (
                            organizers.map((organizer) => (
                              <option key={organizer.id} value={organizer.id}>
                                {organizer.name}
                              </option>
                            ))
                          )}
                        </select>
                        <small id="organizer-help" className="muted">
                          Selecciona el organizador responsable del evento.
                        </small>
                      </div>
                    )}
                    <label className="span-2">
                      Descripción
                      <textarea
                        value={fields.description}
                        onChange={(e) => update("description", e.target.value)}
                        maxLength={4000}
                      />
                    </label>
                    <label>
                      Nombre del recinto
                      <input
                        value={fields.venue_name}
                        onChange={(e) => update("venue_name", e.target.value)}
                        required
                        maxLength={150}
                      />
                    </label>
                    <label>
                      Dirección
                      <input
                        value={fields.venue_address}
                        onChange={(e) =>
                          update("venue_address", e.target.value)
                        }
                        required
                        maxLength={255}
                      />
                    </label>
                    <label>
                      Fecha y hora de inicio
                      <input
                        type="datetime-local"
                        value={fields.starts_at}
                        onChange={(e) => update("starts_at", e.target.value)}
                        required
                      />
                    </label>
                    <label>
                      Fecha y hora de finalización
                      <input
                        type="datetime-local"
                        value={fields.ends_at}
                        onChange={(e) => update("ends_at", e.target.value)}
                        required
                        min={fields.starts_at}
                      />
                    </label>
                  </div>
                </fieldset>
                {current?.status === "DRAFT" && !current.sections?.length && (
                  <p className="small muted">
                    Agrega al menos una localidad antes de publicar el evento.
                  </p>
                )}
                <div className="form-actions">
                  {current && !terminal && (
                    <Button
                      type="button"
                      variant="destructive"
                      disabled={busy}
                      onClick={() => setRemove(true)}
                    >
                      <Trash2 size={15} />
                      {current.status === "DRAFT"
                        ? "Descartar borrador"
                        : "Cancelar evento"}
                    </Button>
                  )}
                  {!terminal && (
                    <>
                      <Button
                        type="submit"
                        variant={
                          current?.status === "DRAFT" &&
                          current.sections?.length
                            ? "outline"
                            : "default"
                        }
                        disabled={busy}
                      >
                        <Save size={15} />
                        {busy
                          ? "Guardando…"
                          : current
                            ? "Guardar cambios"
                            : "Crear borrador"}
                      </Button>
                      {current?.status === "DRAFT" &&
                        Boolean(current.sections?.length) && (
                          <Button
                            type="button"
                            disabled={busy}
                            onClick={() => void persist("PUBLISHED")}
                          >
                            <Send size={15} />
                            Publicar evento
                          </Button>
                        )}
                    </>
                  )}
                </div>
              </form>
            </Card>
            <div>
              {current ? (
                <SectionManager event={current} onChange={refreshEvent} />
              ) : (
                <Card className="admin-form-card">
                  <h2>Localidades y asientos</h2>
                  <p className="muted small">
                    Primero guarda el evento. Después podrás configurar VIP,
                    general y tribuna, con sus precios y distribución.
                  </p>
                </Card>
              )}
            </div>
          </div>
        </>
      )}

      <Dialog
        open={remove || cancelPublication}
        onOpenChange={(open) => {
          if (!open && !busy) {
            setRemove(false);
            setCancelPublication(false);
          }
        }}
      >
        <DialogContent>
          <DialogTitle>
            {current?.status === "DRAFT"
              ? "¿Descartar este borrador?"
              : "¿Cancelar este evento?"}
          </DialogTitle>
          <DialogDescription>
            {current?.status === "DRAFT"
              ? "El evento dejará de estar disponible para publicación."
              : "Se cancelarán las reservas del evento y se anularán las entradas emitidas. Esta acción no se puede revertir."}
          </DialogDescription>
          <ErrorPanel error={error} />
          <DialogFooter>
            <Button
              variant="outline"
              onClick={() => {
                setRemove(false);
                setCancelPublication(false);
              }}
              disabled={busy}
            >
              Conservar evento
            </Button>
            <Button
              variant="destructive"
              onClick={() => void (remove ? discard() : persist())}
              disabled={busy}
            >
              Confirmar cancelación
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
