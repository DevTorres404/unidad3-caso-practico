"use client";
import { useRef, useState, type FormEvent } from "react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { ArrowLeft, Save, Trash2, ExternalLink } from "lucide-react";
import { api } from "@/lib/api";
import { useResource, useSession } from "@/lib/hooks";
import { rememberManagedEvent, toLocalInput, toUtc } from "@/lib/admin";
import { categories, nextEventStates, statusLabels } from "@/lib/rules";
import type {
  Category,
  Envelope,
  EventStatus,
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

export function EventEditor() {
  const params = useParams<{ id?: string }>();
  const id = params.id;
  const resource = useResource<Envelope<TicketEvent>>(
    id ? `/events/${id}` : null,
    true,
  );
  if (id && resource.loading) return <Loading />;
  if (id && !resource.data)
    return <ErrorPanel error={resource.error} retry={resource.refresh} />;
  return <Editor key={id ?? "new"} initial={resource.data?.data} />;
}
function Editor({ initial }: { initial?: TicketEvent }) {
  const session = useSession();
  const router = useRouter();
  const [current, setCurrent] = useState(initial);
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
  const catalog = useResource<Page<TicketEvent>>(
    initial ? null : "/events?page=1",
  );
  const organizers = [
    ...new Map(
      catalog.data?.data
        .filter((item) => item.organizer)
        .map((item) => [item.organizer_id, item.organizer!]) ?? [],
    ).values(),
  ];
  const terminal =
    current?.status === "CANCELLED" || current?.status === "COMPLETED";
  function update<K extends keyof typeof fields>(
    key: K,
    value: (typeof fields)[K],
  ) {
    setFields((previous) => ({ ...previous, [key]: value }));
    setNotice("");
  }
  async function persist() {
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
      const body = {
        ...fields,
        title: fields.title.trim(),
        venue_name: fields.venue_name.trim(),
        venue_address: fields.venue_address.trim(),
        starts_at: start,
        ends_at: end,
      };
      if (!body.title || !body.venue_name || !body.venue_address)
        throw new Error(
          "Completa el nombre del evento y los datos del recinto.",
        );
      const result = await api<Envelope<TicketEvent>>(
        current ? `/events/${current.id}` : "/events",
        { method: current ? "PUT" : "POST", body, authenticated: true },
      );
      setCurrent(result.data);
      setFields((previous) => ({ ...previous, status: result.data.status }));
      setCancelPublication(false);
      rememberManagedEvent(session!.user.id, result.data.id);
      setNotice(
        current
          ? "Los cambios se guardaron correctamente."
          : "Evento creado. Ahora puedes agregar las localidades.",
      );
      if (!current) router.replace(`/admin/eventos/${result.data.id}`);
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
      await api(`/events/${current.id}`, {
        method: "DELETE",
        authenticated: true,
      });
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
      });
      setCurrent(result.data);
    }
  }
  return (
    <>
      <Link className="back-link" href="/admin/eventos">
        <ArrowLeft size={15} />
        Todos los eventos
      </Link>
      <div className="section-heading">
        <div>
          <h1>{current ? current.title : "Crear evento"}</h1>
          <p className="muted">
            Información y localidades · Fechas en hora de Ecuador
          </p>
        </div>
        {current && (
          <span className={`status status-${current.status.toLowerCase()}`}>
            {statusLabels[current.status]}
          </span>
        )}
      </div>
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
                <label className="span-2">
                  Imagen de portada (URL o ruta local)
                  <input
                    value={fields.image_url}
                    placeholder="/images/events/rock-sinfonico.jpg o https://..."
                    onChange={(e) => update("image_url", e.target.value)}
                    maxLength={500}
                  />
                </label>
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
                            value === "PUBLISHED" && !current?.sections?.length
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
                    <input
                      id="organizer-id"
                      aria-describedby="organizer-help"
                      value={fields.organizer_id}
                      onChange={(e) =>
                        update("organizer_id", e.target.value.trim())
                      }
                      list="organizers"
                      placeholder="Identificador del organizador"
                      pattern="[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}"
                      required
                    />
                    <datalist id="organizers">
                      {organizers.map((organizer) => (
                        <option key={organizer.id} value={organizer.id}>
                          {organizer.name}
                        </option>
                      ))}
                    </datalist>
                    <small id="organizer-help" className="muted">
                      Selecciona un organizador existente de la lista.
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
                    onChange={(e) => update("venue_address", e.target.value)}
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
                <Button type="submit" disabled={busy}>
                  <Save size={15} />
                  {busy
                    ? "Guardando…"
                    : current
                      ? "Guardar cambios"
                      : "Crear borrador"}
                </Button>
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
                Primero guarda el evento. Después podrás configurar VIP, general
                y tribuna, con sus precios y distribución.
              </p>
            </Card>
          )}
          {current?.status === "PUBLISHED" && (
            <Link
              className="button-link secondary wide mt-5"
              href={`/eventos/${current.id}`}
            >
              Ver en el sitio público
              <ExternalLink size={15} />
            </Link>
          )}
        </div>
      </div>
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
