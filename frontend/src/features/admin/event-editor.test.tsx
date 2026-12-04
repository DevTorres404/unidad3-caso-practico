import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { saveSession } from "@/lib/session";
import { navigation } from "@/test/setup";
import { adminSession, event } from "@/test/fixtures";
import { EventEditor } from "./event-editor";

describe("Admin event editor", () => {
  beforeEach(() => {
    saveSession(adminSession);
  });
  it("creates a draft with Ecuador dates and keeps it reachable outside the public catalog", async () => {
    const fetcher = vi.fn().mockImplementation(async (url: string, options?: RequestInit) => {
      if (url.includes("page=")) {
        return Response.json({
          data: [
            {
              ...event,
              organizer: {
                id: event.organizer_id,
                name: "SonicWave Live Productions",
              },
            },
          ],
          meta: { total: 1, current_page: 1, last_page: 1 },
        });
      }
      if (options?.method === "POST") {
        const body = JSON.parse(String(options.body));
        return Response.json({
          data: { ...event, ...body, status: "DRAFT" },
        });
      }
      return Response.json({ data: event });
    });
    vi.stubGlobal("fetch", fetcher);
    render(<EventEditor />);
    await screen.findByRole("option", { name: "SonicWave Live Productions" });
    fireEvent.change(screen.getByLabelText("Nombre del evento"), {
      target: { value: "Nuevo concierto" },
    });
    fireEvent.change(screen.getByLabelText("Organizador"), {
      target: { value: event.organizer_id },
    });
    fireEvent.change(screen.getByLabelText("Nombre del recinto"), {
      target: { value: "Teatro" },
    });
    fireEvent.change(screen.getByLabelText("Dirección"), {
      target: { value: "Quito" },
    });
    fireEvent.change(screen.getByLabelText("Fecha y hora de inicio"), {
      target: { value: "2027-01-15T18:00" },
    });
    fireEvent.change(screen.getByLabelText("Fecha y hora de finalización"), {
      target: { value: "2027-01-15T21:00" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Crear borrador" }));
    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        `/admin/eventos/${event.id}`,
      ),
    );
    const call = fetcher.mock.calls.find(
      ([, options]) => options?.method === "POST",
    );
    expect(call?.[0]).toBe("/api/v1/events");
    expect(JSON.parse(String(call?.[1]?.body))).toMatchObject({
      title: "Nuevo concierto",
      status: "DRAFT",
      starts_at: "2027-01-15T23:00:00.000Z",
      ends_at: "2027-01-16T02:00:00.000Z",
    });
    expect(
      localStorage.getItem(`butaca.managed:luna-live:${adminSession.user.id}`),
    ).toContain(event.id);
  });
  it("prevents publishing an event without localities", async () => {
    navigation.params = { id: event.id };
    vi.stubGlobal(
      "fetch",
      vi.fn().mockResolvedValue(
        Response.json({
          data: { ...event, status: "DRAFT", sections: [] },
        }),
      ),
    );
    render(<EventEditor />);
    await screen.findByDisplayValue("Concierto en Quito");
    expect(screen.getByRole("option", { name: "Publicado" })).toBeDisabled();
  });
  it("requires confirmation before cancelling a published event", async () => {
    navigation.params = { id: event.id };
    const fetcher = vi.fn().mockImplementation((_url: string, options?: RequestInit) => {
      if (options?.method === "DELETE") {
        return Promise.resolve(new Response(null, { status: 204 }));
      }
      return Promise.resolve(Response.json({ data: event }));
    });
    vi.stubGlobal("fetch", fetcher);
    render(<EventEditor />);
    fireEvent.click(
      await screen.findByRole("button", { name: "Cancelar evento" }),
    );
    await screen.findByRole("dialog");
    expect(
      fetcher.mock.calls.some(([, options]) => options?.method === "DELETE"),
    ).toBe(false);
    fireEvent.click(
      screen.getByRole("button", { name: "Confirmar cancelación" }),
    );
    await waitFor(() =>
      expect(
        fetcher.mock.calls.some(
          ([url, options]) =>
            url === `/api/v1/events/${event.id}` &&
            options?.method === "DELETE",
        ),
      ).toBe(true),
    );
    await screen.findByText("El evento quedó cancelado.");
  });

  it("fetches /organizers and pre-selects the bootstrapped organizer when 0 events exist", async () => {
    navigation.params = {};
    const bootstrappedOrganizerId = "org-bootstrapped-1";
    const fetcher = vi
      .fn()
      .mockImplementation(async (url: string, options?: RequestInit) => {
        if (url.endsWith("/organizers")) {
          return Response.json({
            data: [
              {
                id: bootstrappedOrganizerId,
                tenant_id: adminSession.user.tenant_id,
                name: "RockStar Producciones",
                contact_email: "admin@rockstar.test",
              },
            ],
          });
        }
        if (url.includes("/events?page=1")) {
          return Response.json({
            data: [],
            meta: { total: 0, current_page: 1, last_page: 1 },
          });
        }
        if (options?.method === "POST") {
          const body = JSON.parse(String(options.body));
          return Response.json({
            data: { ...event, ...body, id: "evt-new-1", status: "DRAFT" },
          });
        }
        return Response.json({ data: event });
      });
    vi.stubGlobal("fetch", fetcher);

    render(<EventEditor />);

    await screen.findByRole("option", { name: "RockStar Producciones" });
    const organizerSelect = screen.getByLabelText(
      "Organizador",
    ) as HTMLSelectElement;
    expect(organizerSelect.value).toBe(bootstrappedOrganizerId);

    fireEvent.change(screen.getByLabelText("Nombre del evento"), {
      target: { value: "Primer Evento" },
    });
    fireEvent.change(screen.getByLabelText("Nombre del recinto"), {
      target: { value: "Coliseo" },
    });
    fireEvent.change(screen.getByLabelText("Dirección"), {
      target: { value: "Av. Principal 100" },
    });
    fireEvent.change(screen.getByLabelText("Fecha y hora de inicio"), {
      target: { value: "2027-02-10T19:00" },
    });
    fireEvent.change(screen.getByLabelText("Fecha y hora de finalización"), {
      target: { value: "2027-02-10T22:00" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Crear borrador" }));

    await waitFor(() =>
      expect(navigation.router.replace).toHaveBeenCalledWith(
        "/admin/eventos/evt-new-1",
      ),
    );
    const postCall = fetcher.mock.calls.find(
      ([, options]) => options?.method === "POST",
    );
    expect(JSON.parse(String(postCall?.[1]?.body))).toMatchObject({
      title: "Primer Evento",
      organizer_id: bootstrappedOrganizerId,
      status: "DRAFT",
    });
  });
});
