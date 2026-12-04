import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { Catalog } from "./catalog";
import { event } from "@/test/fixtures";

const tenantsPayload = {
  data: [
    {
      id: "10000000-0000-4000-8000-000000000001",
      slug: "luna-live",
      name: "Luna Live Entertainment",
      status: "ACTIVE",
      branding: { primary_color: "#e94f37", accent_color: "#e94f37" },
    },
    {
      id: "20000000-0000-4000-8000-000000000002",
      slug: "arena-pro",
      name: "Arena Pro Deportes & Shows",
      status: "ACTIVE",
      branding: { primary_color: "#2563eb", accent_color: "#2563eb" },
    },
    {
      id: "30000000-0000-4000-8000-000000000003",
      slug: "suspended-org",
      name: "Suspended Org",
      status: "SUSPENDED",
    },
  ],
};

describe("Public catalog", () => {
  it("uses gateway filters, organizer filter, and pagination rather than filtering a demo array", async () => {
    const fetcher = vi.fn().mockImplementation((url: string) => {
      if (url.endsWith("/tenants")) {
        return Promise.resolve(Response.json(tenantsPayload));
      }
      return Promise.resolve(
        Response.json({
          data: [
            {
              ...event,
              title: url.includes("SPORTS")
                ? "Final deportiva"
                : "Concierto en Quito",
              tenant: tenantsPayload.data[0],
            },
            {
              ...event,
              id: "00000000-0000-4000-8000-000000000020",
              title: "Clásico del Estadio",
              category: "SPORTS",
              tenant: tenantsPayload.data[1],
            },
            {
              ...event,
              id: "00000000-0000-4000-8000-000000000030",
              title: "Evento Oculto Suspendido",
              tenant: tenantsPayload.data[2],
            },
          ],
          meta: {
            current_page: url.includes("page=2") ? 2 : 1,
            last_page: 2,
            total: 18,
          },
        }),
      );
    });
    vi.stubGlobal("fetch", fetcher);
    render(<Catalog />);

    await screen.findByRole("heading", { name: "Concierto en Quito" });
    expect(
      screen.getByRole("heading", { name: "Clásico del Estadio" }),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("heading", { name: "Evento Oculto Suspendido" }),
    ).not.toBeInTheDocument();
    expect(
      screen.getAllByText("Luna Live Entertainment").length,
    ).toBeGreaterThanOrEqual(1);
    expect(
      screen.getAllByText("Arena Pro Deportes & Shows").length,
    ).toBeGreaterThanOrEqual(1);
    expect(screen.queryByText("Suspended Org")).not.toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: "Deportes" }));
    await screen.findByRole("heading", { name: "Final deportiva" });
    const eventCalls = () =>
      fetcher.mock.calls.filter(([url]) => String(url).includes("/events?"));
    expect(eventCalls().at(-1)?.[0]).toContain("category=SPORTS");

    fireEvent.click(
      screen.getByRole("button", { name: /Arena Pro Deportes & Shows/ }),
    );
    await waitFor(() =>
      expect(eventCalls().at(-1)?.[0]).toContain("tenant_slug=arena-pro"),
    );

    fireEvent.click(screen.getByRole("button", { name: "Siguiente" }));
    await waitFor(() =>
      expect(eventCalls().at(-1)?.[0]).toContain("page=2"),
    );

    fireEvent.change(screen.getByRole("searchbox"), {
      target: { value: "Quito" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Buscar" }));
    await waitFor(() => {
      expect(eventCalls().at(-1)?.[0]).toContain("q=Quito");
      expect(eventCalls().at(-1)?.[0]).toContain("page=1");
    });
  });

  it("shows service failures with a working retry and never injects fixtures", async () => {
    let eventAttempts = 0;
    const fetcher = vi.fn().mockImplementation((url: string) => {
      if (url.endsWith("/tenants")) {
        return Promise.resolve(Response.json({ data: [] }));
      }
      eventAttempts += 1;
      if (eventAttempts === 1) {
        return Promise.reject(new Error("offline"));
      }
      return Promise.resolve(
        Response.json({
          data: [],
          meta: { current_page: 1, last_page: 1, total: 0 },
        }),
      );
    });
    vi.stubGlobal("fetch", fetcher);
    render(<Catalog />);
    await screen.findByRole("alert");
    expect(screen.queryByText("Concierto en Quito")).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Volver a intentar" }));
    await screen.findByText("Todavía no hay eventos para esta búsqueda");
    expect(eventAttempts).toBe(2);
  });
});
