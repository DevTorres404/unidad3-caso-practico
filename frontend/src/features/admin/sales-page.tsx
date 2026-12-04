"use client";

import { useCallback, useEffect, useState, type FormEvent } from "react";
import Link from "next/link";
import { Filter, RefreshCw, RotateCcw } from "lucide-react";
import { listAdminBookings } from "@/lib/api";
import { useResource } from "@/lib/hooks";
import type {
  AdminBookingSummary,
  BookingStatus,
  Page,
  TicketEvent,
} from "@/lib/models";
import { dateTime, formatCurrencyCents, statusLabels } from "@/lib/rules";
import { tenantPath } from "@/lib/tenant";
import { useTenant } from "@/components/tenant-provider";
import { Empty, ErrorPanel, Loading } from "@/components/feedback";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";

interface SalesLoadState {
  key: string;
  data?: Page<AdminBookingSummary>;
  error?: unknown;
}

export function AdminSalesPage() {
  const { tenantSlug, tenant } = useTenant();
  const [page, setPage] = useState(1);
  const [eventIdInput, setEventIdInput] = useState("");
  const [statusInput, setStatusInput] = useState<BookingStatus | "">("");
  const [fromInput, setFromInput] = useState("");
  const [toInput, setToInput] = useState("");

  const [applied, setApplied] = useState<{
    event_id: string;
    status: BookingStatus | "";
    from: string;
    to: string;
  }>({
    event_id: "",
    status: "",
    from: "",
    to: "",
  });
  const [revision, setRevision] = useState(0);

  const eventsCatalog = useResource<Page<TicketEvent>>(
    "/events?page=1&per_page=100",
    false,
    0,
    { tenantSlug },
  );

  const eventNameById = new Map<string, string>(
    eventsCatalog.data?.data.map((item) => [item.id, item.title]) ?? [],
  );

  const loadKey = `${tenantSlug ?? "none"}:${page}:${applied.event_id}:${applied.status}:${applied.from}:${applied.to}:${revision}`;
  const [state, setState] = useState<SalesLoadState>({ key: "" });

  useEffect(() => {
    let cancelled = false;
    const fromIso = applied.from
      ? new Date(`${applied.from}T00:00:00-05:00`).toISOString()
      : undefined;
    const toIso = applied.to
      ? new Date(`${applied.to}T23:59:59-05:00`).toISOString()
      : undefined;

    void listAdminBookings(
      {
        page,
        per_page: 20,
        event_id: applied.event_id || undefined,
        status: applied.status || undefined,
        from: fromIso,
        to: toIso,
      },
      tenantSlug,
    )
      .then((data) => {
        if (!cancelled) setState({ key: loadKey, data });
      })
      .catch((error) => {
        if (!cancelled) setState({ key: loadKey, error });
      });

    return () => {
      cancelled = true;
    };
  }, [page, applied, tenantSlug, loadKey]);

  const refresh = useCallback(() => setRevision((v) => v + 1), []);
  const visible = state.key === loadKey ? state : undefined;
  const loading = !visible;
  const data = visible?.data;
  const error = visible?.error;

  function applyFilters(e: FormEvent) {
    e.preventDefault();
    setPage(1);
    setApplied({
      event_id: eventIdInput,
      status: statusInput,
      from: fromInput,
      to: toInput,
    });
  }

  function resetFilters() {
    setEventIdInput("");
    setStatusInput("");
    setFromInput("");
    setToInput("");
    setPage(1);
    setApplied({ event_id: "", status: "", from: "", to: "" });
  }

  return (
    <>
      <div className="section-heading">
        <div>
          <h1>Ventas y reservas</h1>
          <p className="muted">
            Historial de reservas y compras registradas en{" "}
            {tenant?.name || tenantSlug}.
          </p>
        </div>
        <Button type="button" variant="outline" onClick={refresh}>
          <RefreshCw size={15} />
          Actualizar
        </Button>
      </div>

      <Card className="admin-form-card mb-6">
        <form onSubmit={applyFilters} className="sales-filter-grid">
          <label>
            Evento
            <select
              aria-label="Filtrar por evento"
              value={eventIdInput}
              onChange={(e) => setEventIdInput(e.target.value)}
            >
              <option value="">Todos los eventos</option>
              {eventsCatalog.data?.data.map((ev) => (
                <option key={ev.id} value={ev.id}>
                  {ev.title}
                </option>
              ))}
            </select>
          </label>
          <label>
            Estado
            <select
              aria-label="Filtrar por estado"
              value={statusInput}
              onChange={(e) =>
                setStatusInput(e.target.value as BookingStatus | "")
              }
            >
              <option value="">Todos los estados</option>
              <option value="CONFIRMED">Confirmada</option>
              <option value="PENDING">Pendiente</option>
              <option value="CANCELLED">Cancelada</option>
              <option value="EXPIRED">Expirada</option>
            </select>
          </label>
          <label>
            Desde
            <input
              type="date"
              aria-label="Fecha desde"
              value={fromInput}
              onChange={(e) => setFromInput(e.target.value)}
            />
          </label>
          <label>
            Hasta
            <input
              type="date"
              aria-label="Fecha hasta"
              value={toInput}
              onChange={(e) => setToInput(e.target.value)}
            />
          </label>
          <div className="sales-filter-actions">
            <Button type="submit">
              <Filter size={15} />
              Filtrar
            </Button>
            <Button type="button" variant="outline" onClick={resetFilters}>
              <RotateCcw size={15} />
              Limpiar
            </Button>
          </div>
        </form>
      </Card>

      <Card className="gap-0 py-0">
        <div className="card-heading">
          <h2>Listado de reservas</h2>
          {data && (
            <span className="small muted">{data.meta.total} registros</span>
          )}
        </div>
        <ErrorPanel error={error} retry={refresh} />
        {loading && <Loading text="Consultando ventas…" />}
        {data && data.data.length === 0 && (
          <Empty title="No hay reservas con los filtros seleccionados">
            <p>Prueba ajustando el rango de fechas, evento o estado.</p>
          </Empty>
        )}
        {data && data.data.length > 0 && (
          <div className="admin-table-wrap">
            <table className="admin-table">
              <thead>
                <tr>
                  <th>Reserva</th>
                  <th>Comprador</th>
                  <th>Evento y asientos</th>
                  <th>Estado</th>
                  <th>Monto total</th>
                  <th>Fecha</th>
                </tr>
              </thead>
              <tbody>
                {data.data.map((booking) => {
                  const eventTitle =
                    eventNameById.get(booking.event_id) || booking.event_id;
                  const eventHref = tenantSlug
                    ? tenantPath(tenantSlug, `admin/eventos/${booking.event_id}`)
                    : `/admin/eventos/${booking.event_id}`;
                  return (
                    <tr key={booking.id}>
                      <td>
                        <code title={booking.id}>
                          {booking.id.slice(0, 8)}…
                        </code>
                      </td>
                      <td>
                        <code>{booking.buyer.identifier}</code>
                      </td>
                      <td>
                        <Link href={eventHref}>{eventTitle}</Link>
                        <small style={{ display: "block" }}>
                          {booking.seats_summary.count}{" "}
                          {booking.seats_summary.count === 1
                            ? "asiento"
                            : "asientos"}
                          {booking.seats_summary.labels.length > 0
                            ? ` · ${booking.seats_summary.labels.join(", ")}`
                            : ""}
                        </small>
                      </td>
                      <td>
                        <span
                          className={`status status-${booking.status.toLowerCase()}`}
                        >
                          {statusLabels[booking.status]}
                        </span>
                      </td>
                      <td>
                        <strong>
                          {formatCurrencyCents(
                            booking.total_amount_cents,
                            booking.currency,
                          )}
                        </strong>
                      </td>
                      <td>{dateTime(booking.created_at)}</td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      {data && data.meta.last_page > 1 && (
        <div className="pagination">
          <Button
            variant="outline"
            disabled={page <= 1}
            onClick={() => setPage(page - 1)}
          >
            Anterior
          </Button>
          <span>
            {data.meta.current_page} / {data.meta.last_page}
          </span>
          <Button
            variant="outline"
            disabled={page >= data.meta.last_page}
            onClick={() => setPage(page + 1)}
          >
            Siguiente
          </Button>
        </div>
      )}
    </>
  );
}
