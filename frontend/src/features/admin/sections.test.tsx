import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { api } from "@/lib/api";
import { event } from "@/test/fixtures";
import { SectionManager } from "./sections";
vi.mock("@/lib/api", async (original) => ({
  ...(await original<typeof import("@/lib/api")>()),
  api: vi.fn(),
}));
const mockedApi = vi.mocked(api);
describe("Localities administration", () => {
  beforeEach(() => mockedApi.mockReset());
  it("converts prices to cents and refreshes the event after saving", async () => {
    mockedApi.mockResolvedValue({ data: { id: "new" } });
    const refresh = vi.fn().mockResolvedValue(undefined);
    render(
      <SectionManager
        event={{ ...event, status: "DRAFT" }}
        onChange={refresh}
      />,
    );
    fireEvent.click(screen.getByRole("button", { name: "Agregar localidad" }));
    await screen.findByRole("dialog");
    fireEvent.change(screen.getByLabelText("Nombre de la localidad"), {
      target: { value: "General" },
    });
    fireEvent.change(screen.getByLabelText("Precio en USD"), {
      target: { value: "12,50" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Guardar localidad" }));
    await waitFor(() =>
      expect(mockedApi).toHaveBeenCalledWith(
        `/events/${event.id}/sections`,
        expect.objectContaining({
          method: "POST",
          authenticated: true,
          body: {
            name: "General",
            category: "GENERAL",
            price_cents: 1250,
            currency: "USD",
            rows_count: 5,
            seats_per_row: 10,
          },
        }),
      ),
    );
    expect(refresh).toHaveBeenCalledTimes(1);
  });
  it("does not offer edits or deletions of already published localities", () => {
    render(<SectionManager event={event} onChange={vi.fn()} />);
    expect(
      screen.queryByRole("button", { name: "Editar VIP" }),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: "Eliminar VIP" }),
    ).not.toBeInTheDocument();
  });
});
