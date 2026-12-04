import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { saveSession } from "@/lib/session";
import { adminSession, event } from "@/test/fixtures";
import { SectionManager } from "./sections";

describe("Localities administration", () => {
  beforeEach(() => {
    saveSession(adminSession);
  });
  it("converts prices to cents and refreshes the event after saving", async () => {
    const fetcher = vi
      .fn()
      .mockResolvedValue(Response.json({ data: { id: "new" } }, { status: 201 }));
    vi.stubGlobal("fetch", fetcher);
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
      expect(fetcher).toHaveBeenCalledWith(
        `/api/v1/events/${event.id}/sections`,
        expect.objectContaining({
          method: "POST",
        }),
      ),
    );
    const [, options] = fetcher.mock.calls[0];
    expect(JSON.parse(String(options.body))).toEqual({
      name: "General",
      category: "GENERAL",
      price_cents: 1250,
      currency: "USD",
      rows_count: 5,
      seats_per_row: 10,
    });
    expect(options.headers.get("Authorization")).toBe(
      `Bearer ${adminSession.token}`,
    );
    expect(options.headers.get("X-Tenant-Slug")).toBe("luna-live");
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
