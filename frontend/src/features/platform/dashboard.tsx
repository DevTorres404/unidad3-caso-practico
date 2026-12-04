"use client";

import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";
import Link from "next/link";
import { ArrowUpRight, Plus, RefreshCw } from "lucide-react";
import {
  createPlatformTenant,
  getPlatformMetricsOverview,
  updatePlatformTenant,
} from "@/lib/api";
import {
  AdminCredentialsBanner,
  AdminPasswordField,
  type CreatedAdminCredentials,
} from "./admin-credentials";
import type { PlatformMetricsOverview, TenantStatus } from "@/lib/models";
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

function formatRevenueMap(revenueByCurrency: Record<string, number>): string {
  const entries = Object.entries(revenueByCurrency ?? {});
  if (entries.length === 0) return formatCurrencyCents(0, "USD");
  return entries
    .map(([currency, cents]) => formatCurrencyCents(cents, currency))
    .join(" · ");
}

interface OverviewState {
  key: number;
  data?: PlatformMetricsOverview;
  error?: unknown;
}

export function PlatformDashboard() {
  const [revision, setRevision] = useState(0);
  const [state, setState] = useState<OverviewState>({ key: -1 });
  const [actionBusyId, setActionBusyId] = useState<string | null>(null);
  const [actionError, setActionError] = useState<unknown>();

  const [createOpen, setCreateOpen] = useState(false);
  const [slug, setSlug] = useState("");
  const [name, setName] = useState("");
  const [primaryColor, setPrimaryColor] = useState("#0a56ea");
  const [tagline, setTagline] = useState("");
  const [adminName, setAdminName] = useState("");
  const [adminEmail, setAdminEmail] = useState("");
  const [adminEmailEdited, setAdminEmailEdited] = useState(false);
  const [adminPassword, setAdminPassword] = useState("");
  const [createdCredentials, setCreatedCredentials] =
    useState<CreatedAdminCredentials | null>(null);
  const [createBusy, setCreateBusy] = useState(false);
  const [createError, setCreateError] = useState<unknown>();
  const creating = useRef(false);

  const resetCreateForm = useCallback(() => {
    setSlug("");
    setName("");
    setTagline("");
    setPrimaryColor("#0a56ea");
    setAdminName("");
    setAdminEmail("");
    setAdminEmailEdited(false);
    setAdminPassword("");
  }, []);

  useEffect(() => {
    let cancelled = false;
    void getPlatformMetricsOverview()
      .then((data) => {
        if (!cancelled) setState({ key: revision, data });
      })
      .catch((error) => {
        if (!cancelled) setState({ key: revision, error });
      });
    return () => {
      cancelled = true;
    };
  }, [revision]);

  const refresh = useCallback(() => {
    setActionError(undefined);
    setRevision((v) => v + 1);
  }, []);

  const visible = state.key === revision ? state : undefined;
  const loading = !visible && !state.data;
  const overview = visible?.data ?? state.data;
  const error = visible?.error;

  async function toggleStatus(tenantId: string, currentStatus: TenantStatus) {
    if (actionBusyId) return;
    setActionBusyId(tenantId);
    setActionError(undefined);
    const nextStatus: TenantStatus =
      currentStatus === "ACTIVE" ? "SUSPENDED" : "ACTIVE";
    try {
      await updatePlatformTenant(tenantId, { status: nextStatus });
      refresh();
    } catch (err) {
      setActionError(err);
    } finally {
      setActionBusyId(null);
    }
  }

  function handleSlugChange(nextValue: string) {
    const normalized = nextValue.toLowerCase();
    setSlug(normalized);
    if (!adminEmailEdited) {
      const clean = normalized.trim();
      setAdminEmail(clean ? `admin@${clean}.test` : "");
    }
  }

  async function submitCreate(e: FormEvent) {
    e.preventDefault();
    if (creating.current) return;
    creating.current = true;
    setCreateBusy(true);
    setCreateError(undefined);
    const trimmedSlug = slug.trim().toLowerCase();
    const trimmedName = name.trim();
    const trimmedAdminName = adminName.trim();
    const trimmedAdminEmail = adminEmail.trim().toLowerCase();
    const rawAdminPassword = adminPassword;
    try {
      const created = await createPlatformTenant({
        slug: trimmedSlug,
        name: trimmedName,
        status: "ACTIVE",
        branding: {
          primary_color: primaryColor.trim() || null,
          tagline: tagline.trim() || null,
          logo_url: null,
        },
        admin: {
          name: trimmedAdminName,
          email: trimmedAdminEmail,
          password: rawAdminPassword,
        },
      });
      setCreatedCredentials({
        organizationName: created.data.name ?? trimmedName,
        organizationSlug: created.data.slug ?? trimmedSlug,
        adminName: created.admin?.name ?? trimmedAdminName,
        email: created.admin?.email ?? trimmedAdminEmail,
        password: rawAdminPassword,
      });
      setCreateOpen(false);
      resetCreateForm();
      refresh();
    } catch (err) {
      setCreateError(err);
    } finally {
      setCreateBusy(false);
      creating.current = false;
    }
  }

  return (
    <>
      <div className="section-heading">
        <div>
          <h1>Consola de plataforma</h1>
          <p className="muted">
            Métricas globales agregadas y administración de organizaciones
            (tenants).
          </p>
        </div>
        <div className="inline-actions">
          <Button type="button" variant="outline" onClick={refresh}>
            <RefreshCw size={15} />
            Actualizar
          </Button>
          <Button
            type="button"
            onClick={() => {
              setCreateError(undefined);
              setCreateOpen(true);
            }}
          >
            <Plus size={16} />
            Crear organización
          </Button>
        </div>
      </div>

      <ErrorPanel error={error || actionError} retry={refresh} />
      {createdCredentials && (
        <AdminCredentialsBanner
          credentials={createdCredentials}
          title="Organización y administrador inicial creados"
          onDismiss={() => setCreatedCredentials(null)}
        />
      )}
      {loading && <Loading text="Recopilando métricas de los servicios…" />}

      {overview && (
        <>
          <div className="admin-metrics platform-kpis">
            <Card>
              <CardContent>
                <p className="metric-label">Organizaciones activas</p>
                <strong className="metric-value">
                  {overview.summary.tenants.active} /{" "}
                  {overview.summary.tenants.total}
                </strong>
                <p className="metric-foot">
                  {overview.summary.tenants.suspended} suspendidas
                </p>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <p className="metric-label">Eventos en plataforma</p>
                <strong className="metric-value">
                  {overview.summary.events.total}
                </strong>
                <p className="metric-foot">
                  {overview.summary.events.PUBLISHED} publicados ·{" "}
                  {overview.summary.events.DRAFT} borradores
                </p>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <p className="metric-label">Asientos vendidos</p>
                <strong className="metric-value">
                  {overview.summary.seats.SOLD} / {overview.summary.seats.total}
                </strong>
                <p className="metric-foot">
                  {overview.summary.seats.RESERVED} reservados ·{" "}
                  {overview.summary.seats.AVAILABLE} disponibles
                </p>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <p className="metric-label">Reservas confirmadas</p>
                <strong className="metric-value">
                  {overview.summary.bookings.CONFIRMED} /{" "}
                  {overview.summary.bookings.total}
                </strong>
                <p className="metric-foot">
                  {overview.summary.bookings.PENDING} pendientes ·{" "}
                  {overview.summary.bookings.CANCELLED} canceladas
                </p>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <p className="metric-label">Boletos emitidos</p>
                <strong className="metric-value">
                  {overview.summary.tickets.ISSUED}
                </strong>
                <p className="metric-foot">
                  {overview.summary.tickets.VOIDED} anulados ·{" "}
                  {overview.summary.tickets.total} totales
                </p>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <p className="metric-label">Ingresos aprobados</p>
                <strong className="metric-value">
                  {formatRevenueMap(
                    overview.summary.payments.revenue_by_currency,
                  )}
                </strong>
                <p className="metric-foot">
                  {overview.summary.payments.APPROVED} pagos aprobados ·{" "}
                  {overview.summary.payments.REJECTED} rechazados
                </p>
              </CardContent>
            </Card>
          </div>

          <Card className="gap-0 py-0">
            <div className="card-heading">
              <h2>Organizaciones registradas</h2>
              <span className="small muted">
                Actualizado:{" "}
                {new Date(overview.generated_at).toLocaleTimeString("es-EC", {
                  timeZone: "America/Guayaquil",
                })}
              </span>
            </div>
            <div className="admin-table-wrap">
              <table className="admin-table">
                <thead>
                  <tr>
                    <th>Organización</th>
                    <th>Estado</th>
                    <th>Eventos</th>
                    <th>Asientos vendidos</th>
                    <th>Reservas</th>
                    <th>Boletos</th>
                    <th>Ingresos aprobados</th>
                    <th>Acciones</th>
                  </tr>
                </thead>
                <tbody>
                  {overview.tenants.map((item) => {
                    const isActive = item.tenant.status === "ACTIVE";
                    const busy = actionBusyId === item.tenant.id;
                    return (
                      <tr key={item.tenant.id}>
                        <td>
                          <strong>{item.tenant.name}</strong>
                          <small>{item.tenant.slug}</small>
                        </td>
                        <td>
                          <span
                            className={`status ${
                              isActive ? "status-confirmed" : "status-cancelled"
                            }`}
                          >
                            {statusLabels[item.tenant.status]}
                          </span>
                        </td>
                        <td>
                          {item.events.PUBLISHED} pub. / {item.events.total}
                        </td>
                        <td>
                          {item.seats.SOLD} / {item.seats.total}
                        </td>
                        <td>
                          {item.bookings.CONFIRMED} conf. /{" "}
                          {item.bookings.total}
                        </td>
                        <td>
                          {item.tickets.ISSUED} emit. ({item.tickets.VOIDED}{" "}
                          anul.)
                        </td>
                        <td>
                          <strong>
                            {formatRevenueMap(
                              item.payments.revenue_by_currency,
                            )}
                          </strong>
                        </td>
                        <td>
                          <div className="inline-actions">
                            <Link
                              href={`/platform/tenants/${item.tenant.id}`}
                              aria-label={`Ver métricas de ${item.tenant.name}`}
                            >
                              Ver métricas
                              <ArrowUpRight className="inline" size={13} />
                            </Link>
                            <Button
                              type="button"
                              size="sm"
                              variant={isActive ? "destructive" : "outline"}
                              disabled={busy}
                              onClick={() =>
                                void toggleStatus(
                                  item.tenant.id,
                                  item.tenant.status,
                                )
                              }
                            >
                              {busy
                                ? "Actualizando…"
                                : isActive
                                  ? "Suspender"
                                  : "Activar"}
                            </Button>
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </Card>
        </>
      )}

      <Dialog
        open={createOpen}
        onOpenChange={(open) => {
          if (!open && !createBusy) setCreateOpen(false);
        }}
      >
        <DialogContent className="sm:max-w-lg">
          <DialogTitle>Crear nueva organización</DialogTitle>
          <DialogDescription>
            Registra un nuevo inquilino (tenant) activo junto con su
            administrador inicial.
          </DialogDescription>
          <form onSubmit={submitCreate}>
            <fieldset disabled={createBusy}>
              <label>
                Nombre visible
                <input
                  value={name}
                  onChange={(e) => setName(e.target.value)}
                  placeholder="Teatro Sol"
                  minLength={2}
                  maxLength={120}
                  required
                />
              </label>
              <label>
                Identificador (slug)
                <input
                  value={slug}
                  onChange={(e) => handleSlugChange(e.target.value)}
                  placeholder="teatro-sol"
                  pattern="^[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])$"
                  minLength={3}
                  maxLength={63}
                  required
                />
              </label>
              <div className="form-grid">
                <label>
                  Color de marca (hex)
                  <input
                    value={primaryColor}
                    onChange={(e) => setPrimaryColor(e.target.value)}
                    pattern="^#[0-9a-fA-F]{6}$"
                    placeholder="#0a56ea"
                  />
                </label>
                <label>
                  Eslogan (opcional)
                  <input
                    value={tagline}
                    onChange={(e) => setTagline(e.target.value)}
                    placeholder="Artes escénicas y conciertos"
                    maxLength={200}
                  />
                </label>
              </div>
              <div className="border-t pt-4">
                <p className="mb-3 text-xs font-semibold uppercase tracking-wide text-slate-600">
                  Credenciales del administrador inicial
                </p>
                <div className="grid gap-3.5">
                  <label>
                    Nombre del administrador
                    <input
                      value={adminName}
                      onChange={(e) => setAdminName(e.target.value)}
                      placeholder="Admin RockStar"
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
                      onChange={(e) => {
                        setAdminEmailEdited(true);
                        setAdminEmail(e.target.value);
                      }}
                      placeholder="admin@teatro-sol.test"
                      maxLength={180}
                      required
                    />
                  </label>
                  <AdminPasswordField
                    label="Contraseña inicial"
                    value={adminPassword}
                    onChange={setAdminPassword}
                  />
                </div>
              </div>
            </fieldset>
            <ErrorPanel error={createError} />
            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                disabled={createBusy}
                onClick={() => setCreateOpen(false)}
              >
                Cancelar
              </Button>
              <Button type="submit" disabled={createBusy}>
                {createBusy ? "Creando…" : "Crear organización"}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </>
  );
}
