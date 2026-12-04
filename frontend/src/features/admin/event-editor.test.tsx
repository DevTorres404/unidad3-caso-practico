import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "@/lib/api";
import { saveSession } from "@/lib/session";
import { navigation } from "@/test/setup";
import { event, session } from "@/test/fixtures";
import { EventEditor } from "./event-editor";
vi.mock("@/lib/api", async (original) => ({
  ...(await original<typeof import("@/lib/api")>()),
  api: vi.fn(),
}));
const mockedApi = vi.mocked(api);
describe("Admin event editor", () => {
  beforeEach(() => {
    saveSession({ ...session, user: { ...session.user, role: "ADMIN" } });
    mockedApi.mockReset();
  });
  it("creates a draft with Ecuador dates and keeps it reachable outside the public catalog", async () => {
    mockedApi.mockImplementation(async (path, options) => {
      if (path.includes("page="))
        return {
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
        };
      if (options?.method === "POST")
        return {
          data: { ...event, ...(options.body as object), status: "DRAFT" },
        };
      return { data: event };
    });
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
        `/t/luna-live/admin/eventos/${event.id}`,
      ),
    );
    const call = mockedApi.mock.calls.find(
      ([, options]) => options?.method === "POST",
    );
    expect(call?.[1]).toMatchObject({
      authenticated: true,
      body: {
        title: "Nuevo concierto",
        status: "DRAFT",
        starts_at: "2027-01-15T23:00:00.000Z",
        ends_at: "2027-01-16T02:00:00.000Z",
      },
    });
    expect(
      localStorage.getItem(`butaca.managed:luna-live:${session.user.id}`),
    ).toContain(event.id);
  });
  it("prevents publishing an event without localities", async () => {
    navigation.params = { tenantSlug: "luna-live", id: event.id };
    mockedApi.mockResolvedValue({
      data: { ...event, status: "DRAFT", sections: [] },
    });
    render(<EventEditor />);
    await screen.findByDisplayValue("Concierto en Quito");
    expect(screen.getByRole("option", { name: "Publicado" })).toBeDisabled();
  });
  it("requires confirmation before cancelling a published event", async () => {
    navigation.params = { tenantSlug: "luna-live", id: event.id };
    mockedApi.mockResolvedValue({ data: event });
    render(<EventEditor />);
    fireEvent.click(
      await screen.findByRole("button", { name: "Cancelar evento" }),
    );
    await screen.findByRole("dialog");
    expect(
      mockedApi.mock.calls.some(([, options]) => options?.method === "DELETE"),
    ).toBe(false);
    fireEvent.click(
      screen.getByRole("button", { name: "Confirmar cancelación" }),
    );
    await waitFor(() =>
      expect(
        mockedApi.mock.calls.some(
          ([path, options]) =>
            path === `/events/${event.id}` &&
            options?.method === "DELETE" &&
            options.authenticated,
        ),
      ).toBe(true),
    );
    await screen.findByText("El evento quedó cancelado.");
  });
});
