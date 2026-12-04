"use client";

import { useCallback, useEffect, useState } from "react";
import { RefreshCw, Ticket } from "lucide-react";
import { listAdminEventTickets } from "@/lib/api";
import { useSession } from "@/lib/hooks";
import type { AdminEventTicketsResponse } from "@/lib/models";
import { dateTime, statusLabels } from "@/lib/rules";
import { Empty, ErrorPanel, Loading } from "@/components/feedback";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";

interface LoadState {
  key: string;
  data?: AdminEventTicketsResponse;
  error?: unknown;
}

export function EventSoldTicketsTab({ eventId }: { eventId: string }) {
  const session = useSession();
  const tenantSlug = session?.user.tenant_slug ?? null;
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState<"ISSUED" | "VOIDED" | "">("");
  const [revision, setRevision] = useState(0);
  const loadKey = `${tenantSlug ?? "none"}:${eventId}:${page}:${status}:${revision}`;
  const [state, setState] = useState<LoadState>({ key: "" });

  useEffect(() => {
    if (!session) return;
    let cancelled = false;
    void listAdminEventTickets(
      eventId,
      { page, per_page: 50, status },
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
  }, [session, eventId, page, status, tenantSlug, loadKey]);

  const refresh = useCallback(() => setRevision((v) => v + 1), []);
  const visible = state.key === loadKey ? state : undefined;
  const loading = !visible;
  const data = visible?.data;
  const error = visible?.error;

  return (
    <div className="mt-4">
      <div className="admin-toolbar">
        <div className="inline-actions">
          <label>
            Estado del boleto
            <select
              aria-label="Filtrar por estado del boleto"
              value={status}
              onChange={(e) => {
                setStatus(e.target.value as "ISSUED" | "VOIDED" | "");
                setPage(1);
              }}
            >
              <option value="">Todos</option>
              <option value="ISSUED">Emitidos</option>
              <option value="VOIDED">Anulados</option>
            </select>
          </label>
        </div>
        <Button type="button" variant="outline" onClick={refresh}>
          <RefreshCw size={15} />
          Actualizar
        </Button>
      </div>

      <Card className="gap-0 py-0">
        <div className="card-heading">
          <h2 className="inline-actions">
            <Ticket size={17} aria-hidden />
            Boletos vendidos
          </h2>
          {data && (
            <span className="small muted">{data.meta.total} boletos</span>
          )}
        </div>
        <ErrorPanel error={error} retry={refresh} />
        {loading && <Loading text="Consultando boletos emitidos…" />}
        {data && data.data.length === 0 && (
          <Empty title="Este evento todavía no tiene boletos vendidos">
            <p>
              Cuando los compradores confirmen sus reservas, los boletos
              emitidos aparecerán aquí.
            </p>
          </Empty>
        )}
        {data && data.data.length > 0 && (
          <div className="admin-table-wrap">
            <table className="admin-table">
              <thead>
                <tr>
                  <th>Código de boleto</th>
                  <th>Asiento</th>
                  <th>Estado de reserva</th>
                  <th>Comprador</th>
                  <th>Emitido el</th>
                  <th>Estado del boleto</th>
                </tr>
              </thead>
              <tbody>
                {data.data.map((ticket) => (
                  <tr key={ticket.id}>
                    <td>
                      <code>{ticket.ticket_code}</code>
                    </td>
                    <td>
                      <strong>{ticket.seat.section_name}</strong>
                      <small>
                        Fila {ticket.seat.row_label} · Asiento{" "}
                        {ticket.seat.seat_number}
                      </small>
                    </td>
                    <td>
                      {ticket.booking.status ? (
                        <span
                          className={`status status-${ticket.booking.status.toLowerCase()}`}
                        >
                          {statusLabels[ticket.booking.status]}
                        </span>
                      ) : (
                        "—"
                      )}
                    </td>
                    <td>
                      <code>{ticket.booking.buyer_identifier}</code>
                    </td>
                    <td>
                      {ticket.issued_at ? dateTime(ticket.issued_at) : "—"}
                    </td>
                    <td>
                      <span
                        className={`status ${
                          ticket.status === "VOIDED"
                            ? "status-cancelled"
                            : "status-confirmed"
                        }`}
                      >
                        {statusLabels[ticket.status]}
                      </span>
                    </td>
                  </tr>
                ))}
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
    </div>
  );
}
