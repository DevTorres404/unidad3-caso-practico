"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { ArrowLeft, RefreshCw } from "lucide-react";
import { getPlatformTenantMetrics, updatePlatformTenant } from "@/lib/api";
import type { TenantMetricsDetail, TenantStatus } from "@/lib/models";
import { formatCurrencyCents, statusLabels } from "@/lib/rules";
import { ErrorPanel, Loading } from "@/components/feedback";
import { Button } from "@/components/ui/button";
import { Card, CardContent } from "@/components/ui/card";

interface DetailState {
  key: string;
  data?: TenantMetricsDetail;
  error?: unknown;
}

export function PlatformTenantDetail() {
  const { tenantId } = useParams<{ tenantId: string }>();
  const [revision, setRevision] = useState(0);
  const loadKey = `${tenantId}:${revision}`;
  const [state, setState] = useState<DetailState>({ key: "" });
  const [toggling, setToggling] = useState(false);
  const [actionError, setActionError] = useState<unknown>();

  useEffect(() => {
    let cancelled = false;
    void getPlatformTenantMetrics(tenantId)
      .then((data) => {
        if (!cancelled) setState({ key: loadKey, data });
      })
      .catch((error) => {
        if (!cancelled) setState({ key: loadKey, error });
      });
    return () => {
      cancelled = true;
    };
  }, [tenantId, loadKey]);

  const refresh = useCallback(() => {
    setActionError(undefined);
    setRevision((v) => v + 1);
  }, []);

  const visible = state.key === loadKey ? state : undefined;
  const detail = visible?.data ?? state.data;
  const loading = !visible && !detail;
  const error = visible?.error;

  async function toggleStatus(current: TenantStatus) {
    if (toggling) return;
    setToggling(true);
    setActionError(undefined);
    try {
      await updatePlatformTenant(tenantId, {
        status: current === "ACTIVE" ? "SUSPENDED" : "ACTIVE",
      });
      refresh();
    } catch (err) {
      setActionError(err);
    } finally {
      setToggling(false);
    }
  }

  return (
    <>
      <Link className="back-link" href="/platform">
        <ArrowLeft size={15} />
        Volver al resumen de plataforma
      </Link>

      <ErrorPanel error={error || actionError} retry={refresh} />
      {loading && <Loading text="Cargando métricas de la organización…" />}

      {detail && (
        <>
          <div className="section-heading">
            <div>
              <span className="eyebrow">
                {detail.tenant.slug} · {detail.tenant.id}
              </span>
              <h1>{detail.tenant.name}</h1>
              {detail.tenant.branding?.tagline && (
                <p className="muted">{detail.tenant.branding.tagline}</p>
              )}
            </div>
            <div className="inline-actions">
              <span
                className={`status ${
                  detail.tenant.status === "ACTIVE"
                    ? "status-confirmed"
                    : "status-cancelled"
                }`}
              >
                {statusLabels[detail.tenant.status]}
              </span>
              <Button type="button" variant="outline" onClick={refresh}>
                <RefreshCw size={15} />
                Actualizar
              </Button>
              <Button
                type="button"
                variant={
                  detail.tenant.status === "ACTIVE" ? "destructive" : "default"
                }
                disabled={toggling}
                onClick={() => void toggleStatus(detail.tenant.status)}
              >
                {toggling
                  ? "Actualizando…"
                  : detail.tenant.status === "ACTIVE"
                    ? "Suspender organización"
                    : "Activar organización"}
              </Button>
            </div>
          </div>

          <div className="platform-detail-grid">
            <Card>
              <CardContent>
                <h2>Eventos</h2>
                <dl className="metric-breakdown">
                  <div>
                    <dt>Publicados</dt>
                    <dd>{detail.events.PUBLISHED}</dd>
                  </div>
                  <div>
                    <dt>Borradores</dt>
                    <dd>{detail.events.DRAFT}</dd>
                  </div>
                  <div>
                    <dt>Finalizados</dt>
                    <dd>{detail.events.COMPLETED}</dd>
                  </div>
                  <div>
                    <dt>Cancelados</dt>
                    <dd>{detail.events.CANCELLED}</dd>
                  </div>
                  <div className="total-row">
                    <dt>Total</dt>
                    <dd>{detail.events.total}</dd>
                  </div>
                </dl>
              </CardContent>
            </Card>

            <Card>
              <CardContent>
                <h2>Asientos</h2>
                <dl className="metric-breakdown">
                  <div>
                    <dt>Disponibles</dt>
                    <dd>{detail.seats.AVAILABLE}</dd>
                  </div>
                  <div>
                    <dt>Reservados</dt>
                    <dd>{detail.seats.RESERVED}</dd>
                  </div>
                  <div>
                    <dt>Vendidos</dt>
                    <dd>{detail.seats.SOLD}</dd>
                  </div>
                  <div className="total-row">
                    <dt>Capacidad total</dt>
                    <dd>{detail.seats.total}</dd>
                  </div>
                </dl>
              </CardContent>
            </Card>

            <Card>
              <CardContent>
                <h2>Reservas</h2>
                <dl className="metric-breakdown">
                  <div>
                    <dt>Confirmadas</dt>
                    <dd>{detail.bookings.CONFIRMED}</dd>
                  </div>
                  <div>
                    <dt>Pendientes</dt>
                    <dd>{detail.bookings.PENDING}</dd>
                  </div>
                  <div>
                    <dt>Canceladas</dt>
                    <dd>{detail.bookings.CANCELLED}</dd>
                  </div>
                  <div>
                    <dt>Expiradas</dt>
                    <dd>{detail.bookings.EXPIRED}</dd>
                  </div>
                  <div className="total-row">
                    <dt>Total</dt>
                    <dd>{detail.bookings.total}</dd>
                  </div>
                </dl>
              </CardContent>
            </Card>

            <Card>
              <CardContent>
                <h2>Boletos</h2>
                <dl className="metric-breakdown">
                  <div>
                    <dt>Emitidos</dt>
                    <dd>{detail.tickets.ISSUED}</dd>
                  </div>
                  <div>
                    <dt>Anulados</dt>
                    <dd>{detail.tickets.VOIDED}</dd>
                  </div>
                  <div className="total-row">
                    <dt>Total</dt>
                    <dd>{detail.tickets.total}</dd>
                  </div>
                </dl>
              </CardContent>
            </Card>

            <Card className="platform-payments-card">
              <CardContent>
                <h2>Pagos e ingresos aprobados</h2>
                <dl className="metric-breakdown">
                  <div>
                    <dt>Pagos aprobados</dt>
                    <dd>{detail.payments.APPROVED}</dd>
                  </div>
                  <div>
                    <dt>Pagos rechazados</dt>
                    <dd>{detail.payments.REJECTED}</dd>
                  </div>
                  <div>
                    <dt>Total de intentos</dt>
                    <dd>{detail.payments.total}</dd>
                  </div>
                  {Object.entries(detail.payments.revenue_by_currency ?? {})
                    .length === 0 ? (
                    <div className="total-row">
                      <dt>Ingresos (USD)</dt>
                      <dd>{formatCurrencyCents(0, "USD")}</dd>
                    </div>
                  ) : (
                    Object.entries(detail.payments.revenue_by_currency).map(
                      ([currency, cents]) => (
                        <div key={currency} className="total-row">
                          <dt>Ingresos ({currency})</dt>
                          <dd>{formatCurrencyCents(cents, currency)}</dd>
                        </div>
                      ),
                    )
                  )}
                </dl>
              </CardContent>
            </Card>
          </div>
        </>
      )}
    </>
  );
}
