"use client";

import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { ArrowLeft, Plus, RefreshCw } from "lucide-react";
import {
  createPlatformTenantAdmin,
  getPlatformTenantMetrics,
  listPlatformTenantAdmins,
  updatePlatformTenant,
} from "@/lib/api";
import type {
  TenantAdminSummary,
  TenantMetricsDetail,
  TenantStatus,
} from "@/lib/models";
import { formatCurrencyCents, statusLabels } from "@/lib/rules";
import { ErrorPanel, Loading } from "@/components/feedback";
import { Button } from "@/components/ui/button";
import { Card, CardContent } from "@/components/ui/card";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogTitle,
} from "@/components/ui/dialog";
import {
  AdminCredentialsBanner,
  AdminPasswordField,
  type CreatedAdminCredentials,
} from "./admin-credentials";

interface DetailState {
  key: string;
  data?: TenantMetricsDetail;
  error?: unknown;
}

interface AdminsState {
  key: string;
  data?: TenantAdminSummary[];
  error?: unknown;
}

export function PlatformTenantDetail() {
  const { tenantId } = useParams<{ tenantId: string }>();
  const [revision, setRevision] = useState(0);
  const [adminsRevision, setAdminsRevision] = useState(0);
  const loadKey = `${tenantId}:${revision}`;
  const adminsLoadKey = `${tenantId}:${revision}:${adminsRevision}`;
  const [state, setState] = useState<DetailState>({ key: "" });
  const [adminsState, setAdminsState] = useState<AdminsState>({ key: "" });
  const [toggling, setToggling] = useState(false);
  const [actionError, setActionError] = useState<unknown>();

  const [adminModalOpen, setAdminModalOpen] = useState(false);
  const [adminName, setAdminName] = useState("");
  const [adminEmail, setAdminEmail] = useState("");
  const [adminPassword, setAdminPassword] = useState("");
  const [adminBusy, setAdminBusy] = useState(false);
  const [adminFormError, setAdminFormError] = useState<unknown>();
  const [createdCredentials, setCreatedCredentials] =
    useState<CreatedAdminCredentials | null>(null);
  const creatingAdmin = useRef(false);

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

  useEffect(() => {
    let cancelled = false;
    void listPlatformTenantAdmins(tenantId)
      .then((data) => {
        if (!cancelled) setAdminsState({ key: adminsLoadKey, data });
      })
      .catch((error) => {
        if (!cancelled) setAdminsState({ key: adminsLoadKey, error });
      });
    return () => {
      cancelled = true;
    };
  }, [tenantId, adminsLoadKey]);

  const refresh = useCallback(() => {
    setActionError(undefined);
    setRevision((v) => v + 1);
  }, []);

  const refreshAdmins = useCallback(() => {
    setAdminsRevision((v) => v + 1);
  }, []);

  const visible = state.key === loadKey ? state : undefined;
  const detail = visible?.data ?? state.data;
  const loading = !visible && !detail;
  const error = visible?.error;

  const visibleAdmins =
    adminsState.key === adminsLoadKey ? adminsState : undefined;
  const admins = visibleAdmins?.data ?? adminsState.data ?? [];
  const adminsLoading = !visibleAdmins && !adminsState.data;
  const adminsError = visibleAdmins?.error;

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

  async function submitCreateAdmin(e: FormEvent) {
    e.preventDefault();
    if (creatingAdmin.current) return;
    creatingAdmin.current = true;
    setAdminBusy(true);
    setAdminFormError(undefined);
    const trimmedName = adminName.trim();
    const trimmedEmail = adminEmail.trim().toLowerCase();
    const rawPassword = adminPassword;
    try {
      const created = await createPlatformTenantAdmin(tenantId, {
        name: trimmedName,
        email: trimmedEmail,
        password: rawPassword,
      });
      setCreatedCredentials({
        organizationName: detail?.tenant.name ?? created.tenant_name ?? "",
        organizationSlug: detail?.tenant.slug ?? created.tenant_slug ?? "",
        adminName: created.name ?? trimmedName,
        email: created.email ?? trimmedEmail,
        password: rawPassword,
      });
      setAdminModalOpen(false);
      setAdminName("");
      setAdminEmail("");
      setAdminPassword("");
      refreshAdmins();
    } catch (err) {
      setAdminFormError(err);
    } finally {
      setAdminBusy(false);
      creatingAdmin.current = false;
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

            <Card className="platform-payments-card gap-0 py-0">
              <div className="card-heading">
                <h2>Administradores de la organización</h2>
                <Button
                  type="button"
                  size="sm"
                  onClick={() => {
                    setAdminFormError(undefined);
                    setAdminModalOpen(true);
                  }}
                >
                  <Plus size={15} />
                  Nuevo administrador
                </Button>
              </div>
              <CardContent className="p-0">
                {createdCredentials && (
                  <div className="px-5 pt-4">
                    <AdminCredentialsBanner
                      credentials={createdCredentials}
                      title="Administrador creado"
                      onDismiss={() => setCreatedCredentials(null)}
                    />
                  </div>
                )}
                {adminsError ? (
                  <div className="p-5">
                    <ErrorPanel error={adminsError} retry={refreshAdmins} />
                  </div>
                ) : adminsLoading ? (
                  <div className="p-5">
                    <Loading text="Cargando administradores…" />
                  </div>
                ) : admins.length === 0 ? (
                  <p className="muted p-5 text-sm">
                    No hay administradores registrados para esta organización.
                  </p>
                ) : (
                  <div className="admin-table-wrap">
                    <table className="admin-table">
                      <thead>
                        <tr>
                          <th>Nombre</th>
                          <th>Correo</th>
                          <th>Rol</th>
                          <th>Registro</th>
                        </tr>
                      </thead>
                      <tbody>
                        {admins.map((admin) => (
                          <tr key={admin.id}>
                            <td>
                              <strong>{admin.name}</strong>
                            </td>
                            <td>
                              <code>{admin.email}</code>
                            </td>
                            <td>
                              <span className="status status-confirmed">
                                {admin.role}
                              </span>
                            </td>
                            <td>
                              {admin.created_at
                                ? new Date(admin.created_at).toLocaleString(
                                    "es-EC",
                                    { timeZone: "America/Guayaquil" },
                                  )
                                : "Sembrado"}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
              </CardContent>
            </Card>
          </div>

          <Dialog
            open={adminModalOpen}
            onOpenChange={(open) => {
              if (!open && !adminBusy) setAdminModalOpen(false);
            }}
          >
            <DialogContent className="sm:max-w-md">
              <DialogTitle>Nuevo administrador</DialogTitle>
              <DialogDescription>
                Crea una cuenta con rol ADMIN vinculada a {detail.tenant.name}.
              </DialogDescription>
              <form onSubmit={submitCreateAdmin}>
                <fieldset disabled={adminBusy}>
                  <label>
                    Nombre del administrador
                    <input
                      value={adminName}
                      onChange={(e) => setAdminName(e.target.value)}
                      placeholder="Admin Operaciones"
                      minLength={2}
                      maxLength={120}
                      required
                    />
                  </label>
                  <label>
                    Correo de acceso
                    <input
                      type="email"
                      value={adminEmail}
                      onChange={(e) => setAdminEmail(e.target.value)}
                      placeholder={`operaciones@${detail.tenant.slug}.test`}
                      maxLength={180}
                      required
                    />
                  </label>
                  <AdminPasswordField
                    label="Contraseña inicial"
                    value={adminPassword}
                    onChange={setAdminPassword}
                  />
                </fieldset>
                <ErrorPanel error={adminFormError} />
                <DialogFooter>
                  <Button
                    type="button"
                    variant="outline"
                    disabled={adminBusy}
                    onClick={() => setAdminModalOpen(false)}
                  >
                    Cancelar
                  </Button>
                  <Button type="submit" disabled={adminBusy}>
                    {adminBusy ? "Creando…" : "Crear administrador"}
                  </Button>
                </DialogFooter>
              </form>
            </DialogContent>
          </Dialog>
        </>
      )}
    </>
  );
}
