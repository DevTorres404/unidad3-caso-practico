"use client";

import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
  type ReactNode,
} from "react";
import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { ArrowLeft, Building2 } from "lucide-react";
import { api, ApiError, getTenant, listTenants } from "@/lib/api";
import { useActiveTenantSlug, useSession } from "@/lib/hooks";
import type { Tenant, User } from "@/lib/models";
import { saveSession } from "@/lib/session";
import {
  getActiveTenantSlug,
  setActiveTenantSlug,
  tenantAccentStyle,
  tenantPath,
} from "@/lib/tenant";
import { ErrorPanel, Loading } from "./feedback";

interface TenantContextValue {
  tenantSlug: string | null;
  tenant: Tenant | null;
  tenants: Tenant[];
  loading: boolean;
  error: unknown;
  refresh: () => void;
  switchTenant: (newSlug: string) => void;
}

const TenantContext = createContext<TenantContextValue | null>(null);

interface TenantLoadState {
  key: string;
  tenant: Tenant | null;
  tenants: Tenant[];
  error?: unknown;
}

export function TenantProvider({
  tenantSlug,
  children,
}: {
  tenantSlug: string;
  children: ReactNode;
}) {
  const router = useRouter();
  const [revision, setRevision] = useState(0);
  const loadKey = `${tenantSlug}:${revision}`;
  const [state, setState] = useState<TenantLoadState>({
    key: "",
    tenant: null,
    tenants: [],
  });

  useEffect(() => {
    setActiveTenantSlug(tenantSlug);
    return () => {
      if (getActiveTenantSlug() === tenantSlug) {
        setActiveTenantSlug(null);
      }
    };
  }, [tenantSlug]);

  useEffect(() => {
    const controller = new AbortController();
    let cancelled = false;

    void Promise.all([getTenant(tenantSlug), listTenants().catch(() => [])])
      .then(([resolved, activeList]) => {
        if (cancelled || controller.signal.aborted) return;
        setState({
          key: loadKey,
          tenant: resolved,
          tenants: activeList,
        });
      })
      .catch((err) => {
        if (cancelled || controller.signal.aborted) return;
        setState({
          key: loadKey,
          tenant: null,
          tenants: [],
          error: err,
        });
      });

    return () => {
      cancelled = true;
      controller.abort();
    };
  }, [tenantSlug, loadKey]);

  const visible = state.key === loadKey ? state : undefined;
  const tenant = visible?.tenant ?? null;
  const tenants = useMemo(() => visible?.tenants ?? [], [visible?.tenants]);
  const loading = !visible;
  const error = visible?.error;

  const session = useSession(tenantSlug);
  useEffect(() => {
    if (!session || loading || error) return;
    const controller = new AbortController();
    void api<User>("/auth/me", {
      authenticated: true,
      tenantSlug,
      signal: controller.signal,
    })
      .then((user) => {
        if (
          !controller.signal.aborted &&
          JSON.stringify(user) !== JSON.stringify(session.user)
        ) {
          saveSession({ ...session, user }, tenantSlug);
        }
      })
      .catch(() => {
        /* api() clears invalid or mismatched sessions. */
      });
    return () => controller.abort();
  }, [session, tenantSlug, loading, error]);

  const refresh = useCallback(() => setRevision((v) => v + 1), []);

  const switchTenant = useCallback(
    (newSlug: string) => {
      const target = newSlug.trim().toLowerCase();
      if (!target || target === tenantSlug) return;
      router.push(tenantPath(target));
    },
    [router, tenantSlug],
  );

  const value = useMemo<TenantContextValue>(
    () => ({
      tenantSlug,
      tenant,
      tenants,
      loading,
      error,
      refresh,
      switchTenant,
    }),
    [tenantSlug, tenant, tenants, loading, error, refresh, switchTenant],
  );

  const statusCode = error instanceof ApiError ? error.status : 0;

  return (
    <TenantContext.Provider value={value}>
      <div style={tenantAccentStyle(tenant)}>
        {loading && !tenant ? (
          <main className="container page-section">
            <Loading text="Cargando organización…" />
          </main>
        ) : error ? (
          <main className="container page-section">
            <div className="empty-state">
              <Building2 size={38} aria-hidden />
              <span className="eyebrow">
                {statusCode === 403
                  ? "ORGANIZACIÓN SUSPENDIDA"
                  : statusCode === 404
                    ? "ORGANIZACIÓN NO ENCONTRADA"
                    : "NO SE PUDO CARGAR LA ORGANIZACIÓN"}
              </span>
              <h1>
                {statusCode === 403
                  ? "Esta organización no está disponible"
                  : statusCode === 404
                    ? "Organización no encontrada"
                    : "Error al conectar con la organización"}
              </h1>
              <ErrorPanel error={error} retry={refresh} />
              <Link className="button-link" href="/">
                <ArrowLeft size={16} />
                Seleccionar otra organización
              </Link>
            </div>
          </main>
        ) : (
          children
        )}
      </div>
    </TenantContext.Provider>
  );
}

export function useTenant(): TenantContextValue {
  const ctx = useContext(TenantContext);
  const params = useParams<{ tenantSlug?: string }>();
  const router = useRouter();
  const activeSlug = useActiveTenantSlug();

  if (ctx) return ctx;

  const fallbackSlug = params?.tenantSlug ?? activeSlug ?? null;
  return {
    tenantSlug: fallbackSlug,
    tenant: null,
    tenants: [],
    loading: false,
    error: undefined,
    refresh: () => {},
    switchTenant: (newSlug: string) => {
      const target = newSlug.trim().toLowerCase();
      if (target) router.push(tenantPath(target));
    },
  };
}
