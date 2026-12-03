import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { Catalog } from "./catalog";
import { event } from "@/test/fixtures";
describe("Public catalog", () => {
  it("uses gateway filters and pagination rather than filtering a demo array", async () => {
    const fetcher = vi
      .fn()
      .mockImplementation((url: string) =>
        Promise.resolve(
          Response.json({
            data: [
              {
                ...event,
                title: url.includes("SPORTS")
                  ? "Final deportiva"
                  : "Concierto en Quito",
              },
            ],
            meta: {
              current_page: url.includes("page=2") ? 2 : 1,
              last_page: 2,
              total: 18,
            },
          }),
        ),
      );
    vi.stubGlobal("fetch", fetcher);
    render(<Catalog />);
    await screen.findByRole("heading", { name: "Concierto en Quito" });
    fireEvent.click(screen.getByRole("button", { name: "Deportes" }));
    await screen.findByRole("heading", { name: "Final deportiva" });
    expect(fetcher.mock.calls.at(-1)?.[0]).toContain("category=SPORTS");
    fireEvent.click(screen.getByRole("button", { name: "Siguiente" }));
    await waitFor(() =>
      expect(fetcher.mock.calls.at(-1)?.[0]).toContain("page=2"),
    );
    fireEvent.change(screen.getByRole("searchbox"), {
      target: { value: "Quito" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Buscar" }));
    await waitFor(() => {
      expect(fetcher.mock.calls.at(-1)?.[0]).toContain("q=Quito");
      expect(fetcher.mock.calls.at(-1)?.[0]).toContain("page=1");
    });
  });
  it("shows service failures with a working retry and never injects fixtures", async () => {
    const fetcher = vi
      .fn()
      .mockRejectedValueOnce(new Error("offline"))
      .mockResolvedValue(
        Response.json({
          data: [],
          meta: { current_page: 1, last_page: 1, total: 0 },
        }),
      );
    vi.stubGlobal("fetch", fetcher);
    render(<Catalog />);
    await screen.findByRole("alert");
    expect(screen.queryByText("Concierto en Quito")).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Volver a intentar" }));
    await screen.findByText("Todavía no hay eventos para esta búsqueda");
    expect(fetcher).toHaveBeenCalledTimes(2);
  });
});
