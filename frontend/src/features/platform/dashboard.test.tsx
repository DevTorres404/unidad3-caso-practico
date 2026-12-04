import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { PlatformDashboard } from "./dashboard";
import { PlatformTenantDetail } from "./tenant-detail";
import { writeSession } from "@/lib/session";
import { navigation } from "@/test/setup";
import type {
  PlatformMetricsOverview,
  Session,
  TenantAdminSummary,
  TenantMetricsDetail,
} from "@/lib/models";

const superAdminSession: Session = {
  token: "platform-token",
  expiresAt: Date.now() + 3600000,
  user: {
    id: "sa-1",
    email: "superadmin@platform.local",
    name: "Super Admin",
    role: "SUPER_ADMIN",
    tenant_id: null,
    tenant_slug: null,
  },
};

const overviewFixture: PlatformMetricsOverview = {
  generated_at: "2026-12-04T12:00:00Z",
  summary: {
    tenants: { total: 2, active: 2, suspended: 0 },
    events: { DRAFT: 0, PUBLISHED: 6, COMPLETED: 0, CANCELLED: 0, total: 6 },
    seats: { AVAILABLE: 220, RESERVED: 2, SOLD: 6, total: 228 },
    bookings: { PENDING: 1, CONFIRMED: 3, CANCELLED: 0, EXPIRED: 0, total: 4 },
    tickets: { ISSUED: 6, VOIDED: 0, total: 6 },
    payments: {
      APPROVED: 3,
      REJECTED: 0,
      total: 3,
      revenue_by_currency: { USD: 95000 },
    },
  },
  tenants: [
    {
      tenant: {
        id: "10000000-0000-4000-8000-000000000001",
        slug: "luna-live",
        name: "Luna Live Entertainment",
        status: "ACTIVE",
      },
      events: { DRAFT: 0, PUBLISHED: 3, COMPLETED: 0, CANCELLED: 0, total: 3 },
      seats: { AVAILABLE: 100, RESERVED: 2, SOLD: 4, total: 106 },
      bookings: { PENDING: 1, CONFIRMED: 2, CANCELLED: 0, EXPIRED: 0, total: 3 },
      tickets: { ISSUED: 4, VOIDED: 0, total: 4 },
      payments: {
        APPROVED: 2,
        REJECTED: 0,
        total: 2,
        revenue_by_currency: { USD: 60000 },
      },
    },
    {
      tenant: {
        id: "20000000-0000-4000-8000-000000000002",
        slug: "arena-pro",
        name: "Arena Pro Deportes & Shows",
        status: "ACTIVE",
      },
      events: { DRAFT: 0, PUBLISHED: 3, COMPLETED: 0, CANCELLED: 0, total: 3 },
      seats: { AVAILABLE: 120, RESERVED: 0, SOLD: 2, total: 122 },
      bookings: { PENDING: 0, CONFIRMED: 1, CANCELLED: 0, EXPIRED: 0, total: 1 },
      tickets: { ISSUED: 2, VOIDED: 0, total: 2 },
      payments: {
        APPROVED: 1,
        REJECTED: 0,
        total: 1,
        revenue_by_currency: { USD: 35000 },
      },
    },
  ],
};

describe("Platform SUPER_ADMIN dashboard and tenant detail", () => {
  it("renders global KPIs, tenant metrics table, and allows creating with admin credentials and suspending tenants", async () => {
    writeSession(superAdminSession);
    const writeText = vi.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, "clipboard", {
      value: { writeText },
      configurable: true,
    });

    const fetcher = vi.fn().mockImplementation((url: string, init?: RequestInit) => {
      if (url.endsWith("/platform/metrics/overview")) {
        return Promise.resolve(Response.json(overviewFixture));
      }
      if (url.endsWith("/platform/tenants") && init?.method === "POST") {
        const body = JSON.parse(String(init.body));
        return Promise.resolve(
          Response.json(
            {
              data: {
                id: "30000000-0000-4000-8000-000000000003",
                slug: body.slug,
                name: body.name,
                status: "ACTIVE",
              },
              admin: {
                id: "adm-jazz-1",
                name: body.admin.name,
                email: body.admin.email,
                role: "ADMIN",
                tenant_id: "30000000-0000-4000-8000-000000000003",
                tenant_slug: body.slug,
                tenant_name: body.name,
                created_at: "2026-12-04T20:00:00Z",
              },
            },
            { status: 201 },
          ),
        );
      }
      if (url.includes("/platform/tenants/") && init?.method === "PATCH") {
        return Promise.resolve(
          Response.json({
            data: {
              ...overviewFixture.tenants[0].tenant,
              status: "SUSPENDED",
            },
          }),
        );
      }
      return Promise.resolve(Response.json({ data: [] }));
    });
    vi.stubGlobal("fetch", fetcher);

    render(<PlatformDashboard />);

    await screen.findByText("Luna Live Entertainment");
    expect(screen.getByText("Arena Pro Deportes & Shows")).toBeInTheDocument();
    expect(screen.getByText(/950/)).toBeInTheDocument();

    // Suspend luna-live
    const suspendButtons = screen.getAllByRole("button", { name: "Suspender" });
    fireEvent.click(suspendButtons[0]);
    await waitFor(() =>
      expect(
        fetcher.mock.calls.some(
          ([url, init]) =>
            String(url).includes(
              "/platform/tenants/10000000-0000-4000-8000-000000000001",
            ) && init?.method === "PATCH",
        ),
      ).toBe(true),
    );

    // Create a new tenant via modal with admin credentials
    fireEvent.click(screen.getByRole("button", { name: "Crear organización" }));
    fireEvent.change(screen.getByLabelText("Nombre visible"), {
      target: { value: "Jazz Club" },
    });
    fireEvent.change(screen.getByLabelText("Identificador (slug)"), {
      target: { value: "jazz-club" },
    });

    const emailInput = screen.getByLabelText(
      "Correo de acceso",
    ) as HTMLInputElement;
    expect(emailInput.value).toBe("admin@jazz-club.test");

    // Manual edit stops auto-overwrite when slug changes again
    fireEvent.change(emailInput, {
      target: { value: "owner@jazz-club.test" },
    });
    fireEvent.change(screen.getByLabelText("Identificador (slug)"), {
      target: { value: "jazz-club-live" },
    });
    expect(emailInput.value).toBe("owner@jazz-club.test");

    fireEvent.change(screen.getByLabelText("Nombre del administrador"), {
      target: { value: "Admin Jazz" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Generar contraseña" }));
    const passwordInput = screen.getByLabelText(
      "Contraseña inicial",
    ) as HTMLInputElement;
    const generatedPassword = passwordInput.value;
    expect(generatedPassword.length).toBeGreaterThanOrEqual(12);
    expect(passwordInput.type).toBe("text");

    fireEvent.click(
      screen.getByRole("button", { name: "Ocultar contraseña" }),
    );
    expect(passwordInput.type).toBe("password");

    const submitButtons = screen.getAllByRole("button", {
      name: "Crear organización",
    });
    fireEvent.click(submitButtons[submitButtons.length - 1]);

    await waitFor(() =>
      expect(
        fetcher.mock.calls.some(
          ([url, init]) =>
            String(url).endsWith("/platform/tenants") &&
            init?.method === "POST",
        ),
      ).toBe(true),
    );

    const postCall = fetcher.mock.calls.find(
      ([url, init]) =>
        String(url).endsWith("/platform/tenants") && init?.method === "POST",
    );
    expect(JSON.parse(String(postCall?.[1]?.body))).toMatchObject({
      slug: "jazz-club-live",
      name: "Jazz Club",
      admin: {
        name: "Admin Jazz",
        email: "owner@jazz-club.test",
        password: generatedPassword,
      },
    });

    await screen.findByText("Organización y administrador inicial creados");
    expect(screen.getByText("owner@jazz-club.test")).toBeInTheDocument();
    expect(screen.getByText("/ingresar")).toBeInTheDocument();

    fireEvent.click(
      screen.getByRole("button", { name: "Copiar credenciales" }),
    );
    await screen.findByRole("button", { name: "Copiado" });
    expect(writeText).toHaveBeenCalledWith(
      expect.stringContaining("owner@jazz-club.test"),
    );
  });

  it("renders PlatformTenantDetail drill-down metrics, lists admins, and creates an additional admin", async () => {
    writeSession(superAdminSession);
    navigation.params = { tenantId: "10000000-0000-4000-8000-000000000001" };
    const detailFixture: TenantMetricsDetail = {
      generated_at: "2026-12-04T12:00:00Z",
      ...overviewFixture.tenants[0],
      tenant: {
        ...overviewFixture.tenants[0].tenant,
        branding: {
          primary_color: "#e94f37",
          logo_url: null,
          tagline: "Conciertos",
        },
      },
    };

    const adminsList: TenantAdminSummary[] = [
      {
        id: "10000000-0000-4000-8000-000000000101",
        name: "Admin Luna Live",
        email: "admin@luna-live.test",
        role: "ADMIN",
        tenant_id: "10000000-0000-4000-8000-000000000001",
        tenant_slug: "luna-live",
        tenant_name: "Luna Live Entertainment",
        created_at: null,
      },
    ];

    const fetcher = vi
      .fn()
      .mockImplementation((url: string, init?: RequestInit) => {
        if (String(url).includes("/admins") && init?.method === "POST") {
          const body = JSON.parse(String(init.body));
          const created = {
            id: "adm-extra-1",
            name: body.name,
            email: body.email,
            role: "ADMIN" as const,
            tenant_id: "10000000-0000-4000-8000-000000000001",
            tenant_slug: "luna-live",
            tenant_name: "Luna Live Entertainment",
            created_at: "2026-12-04T20:15:00Z",
          };
          adminsList.push(created);
          return Promise.resolve(
            Response.json({ data: created }, { status: 201 }),
          );
        }
        if (String(url).includes("/admins")) {
          return Promise.resolve(Response.json({ data: [...adminsList] }));
        }
        return Promise.resolve(Response.json(detailFixture));
      });

    vi.stubGlobal("fetch", fetcher);

    render(<PlatformTenantDetail />);

    await screen.findByRole("heading", { name: "Luna Live Entertainment" });
    expect(screen.getByText(/600/)).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Suspender organización" }),
    ).toBeInTheDocument();

    await screen.findByText("admin@luna-live.test");
    expect(screen.getByText("Admin Luna Live")).toBeInTheDocument();

    fireEvent.click(
      screen.getByRole("button", { name: "Nuevo administrador" }),
    );
    fireEvent.change(screen.getByLabelText("Nombre del administrador"), {
      target: { value: "Operaciones Luna" },
    });
    fireEvent.change(screen.getByLabelText("Correo de acceso"), {
      target: { value: "ops@luna-live.test" },
    });
    fireEvent.change(screen.getByLabelText("Contraseña inicial"), {
      target: { value: "Operaciones123!" },
    });
    fireEvent.click(
      screen.getByRole("button", { name: "Crear administrador" }),
    );

    await screen.findByText("Administrador creado");
    const emailMatches = await screen.findAllByText("ops@luna-live.test");
    expect(emailMatches).toHaveLength(2);
    expect(screen.getByText("Operaciones Luna")).toBeInTheDocument();
  });
});
