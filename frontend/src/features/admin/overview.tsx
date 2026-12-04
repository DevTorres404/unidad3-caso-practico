"use client";
import Link from "next/link";
import { Plus, ArrowUpRight, ReceiptText } from "lucide-react";
import { useResource, useSession } from "@/lib/hooks";
import type { Page, TicketEvent } from "@/lib/models";
import { useManagedEvents } from "@/lib/admin";
import { tenantPath } from "@/lib/tenant";
import { useTenant } from "@/components/tenant-provider";
import { Card, CardContent } from "@/components/ui/card";
import { ErrorPanel, Loading } from "@/components/feedback";
import { EventsTable } from "./events";

export function AdminOverview() {
  const { tenantSlug, tenant } = useTenant();
  const session = useSession(tenantSlug);
  const ids = useManagedEvents(session?.user.id ?? "", tenantSlug);
  const resource = useResource<Page<TicketEvent>>("/events?page=1", false, 0, {
    tenantSlug,
  });

  const newEventHref = tenantSlug
    ? tenantPath(tenantSlug, "admin/eventos/nuevo")
    : "/admin/eventos/nuevo";
  const eventsHref = tenantSlug
    ? tenantPath(tenantSlug, "admin/eventos")
    : "/admin/eventos";
  const salesHref = tenantSlug
    ? tenantPath(tenantSlug, "admin/ventas")
    : "/admin/ventas";

  return (
    <>
      <div className="section-heading">
        <div>
          <h1>Vista general</h1>
          <p className="muted">
            {tenant?.name
              ? `Panel de gestión de ${tenant.name}.`
              : "Organiza los próximos momentos de tu comunidad."}
          </p>
        </div>
        <div className="inline-actions">
          <Link className="button-link secondary" href={salesHref}>
            <ReceiptText size={16} />
            Ver ventas
          </Link>
          <Link className="button-link" href={newEventHref}>
            <Plus size={16} />
            Crear evento
          </Link>
        </div>
      </div>
      <div className="admin-metrics">
        <Card>
          <CardContent>
            <p className="metric-label">Eventos publicados</p>
            <strong className="metric-value">
              {resource.data?.meta.total ?? "—"}
            </strong>
            <p className="metric-foot">Disponibles en la cartelera del tenant</p>
          </CardContent>
        </Card>
        <Card>
          <CardContent>
            <p className="metric-label">Eventos guardados</p>
            <strong className="metric-value">{ids.length}</strong>
            <p className="metric-foot">
              Referencias guardadas en este navegador
            </p>
          </CardContent>
        </Card>
        <Card>
          <CardContent>
            <p className="metric-label">Tu espacio</p>
            <strong className="metric-value" style={{ fontSize: "1.4rem" }}>
              {tenant?.name || "Administración"}
            </strong>
            <p className="metric-foot">
              Eventos, localidades, ventas y boletos
            </p>
          </CardContent>
        </Card>
      </div>
      <Card className="gap-0 py-0">
        <div className="card-heading">
          <h2>Próximos eventos publicados</h2>
          <Link className="small inline-actions" href={eventsHref}>
            Administrar eventos
            <ArrowUpRight size={14} />
          </Link>
        </div>
        <ErrorPanel error={resource.error} retry={resource.refresh} />
        {resource.loading && <Loading />}
        {resource.data && (
          <EventsTable events={resource.data.data.slice(0, 6)} />
        )}
      </Card>
    </>
  );
}
