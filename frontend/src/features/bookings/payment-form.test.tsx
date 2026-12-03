import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { api, ApiError } from "@/lib/api";
import { saveSession } from "@/lib/session";
import { booking, session } from "@/test/fixtures";
import { PaymentForm } from "./payment-form";
vi.mock("@/lib/api", async (original) => ({
  ...(await original<typeof import("@/lib/api")>()),
  api: vi.fn(),
}));
const mockedApi = vi.mocked(api);
const approved = {
  data: { id: "payment-1", status: "APPROVED", booking_id: booking.id },
};
describe("Payment intention", () => {
  beforeEach(() => {
    saveSession(session);
    mockedApi.mockReset();
  });
  it("sends one request for a double click and freezes the payload", async () => {
    let finish!: (value: unknown) => void;
    mockedApi.mockReturnValue(
      new Promise((resolve) => {
        finish = resolve;
      }),
    );
    const processed = vi.fn();
    render(<PaymentForm booking={booking} onProcessed={processed} />);
    const pay = screen.getByRole("button", { name: /Pagar/ });
    fireEvent.click(pay);
    fireEvent.click(pay);
    expect(mockedApi).toHaveBeenCalledTimes(1);
    expect(screen.getByRole("radio", { name: /Billetera/ })).toBeDisabled();
    finish(approved);
    await screen.findByText("Pago aprobado");
    expect(processed).toHaveBeenCalledTimes(1);
  });
  it("reuses the same key and body after a service failure", async () => {
    mockedApi
      .mockRejectedValueOnce(new ApiError(503, "Servicio ocupado"))
      .mockResolvedValueOnce(approved);
    render(<PaymentForm booking={booking} onProcessed={vi.fn()} />);
    fireEvent.click(screen.getByRole("button", { name: /Pagar/ }));
    await screen.findByText("Servicio ocupado");
    fireEvent.click(
      screen.getByRole("button", { name: "Reintentar el mismo pago" }),
    );
    await screen.findByText("Pago aprobado");
    expect(mockedApi.mock.calls[1][1]?.idempotencyKey).toBe(
      mockedApi.mock.calls[0][1]?.idempotencyKey,
    );
    expect(mockedApi.mock.calls[1][1]?.body).toEqual(
      mockedApi.mock.calls[0][1]?.body,
    );
  });
  it("preserves the attempt after the component is remounted", async () => {
    mockedApi.mockRejectedValue(new ApiError(0, "Sin conexión"));
    const first = render(
      <PaymentForm booking={booking} onProcessed={vi.fn()} />,
    );
    fireEvent.click(screen.getByRole("button", { name: /Pagar/ }));
    await screen.findByText("Sin conexión");
    const key = mockedApi.mock.calls[0][1]?.idempotencyKey;
    first.unmount();
    render(<PaymentForm booking={booking} onProcessed={vi.fn()} />);
    fireEvent.click(
      screen.getByRole("button", { name: "Reintentar el mismo pago" }),
    );
    await waitFor(() => expect(mockedApi).toHaveBeenCalledTimes(2));
    expect(mockedApi.mock.calls[1][1]?.idempotencyKey).toBe(key);
  });
  it("honors Retry-After and does not submit expired reservations", async () => {
    mockedApi.mockRejectedValue(new ApiError(503, "Espera", undefined, 3));
    const first = render(
      <PaymentForm booking={booking} onProcessed={vi.fn()} />,
    );
    fireEvent.click(screen.getByRole("button", { name: /Pagar/ }));
    await screen.findByText("Espera");
    expect(
      screen.getByRole("button", { name: "Reintentar el mismo pago" }),
    ).toBeDisabled();
    first.unmount();
    render(
      <PaymentForm
        booking={{
          ...booking,
          id: "expired",
          expires_at: "2020-01-01T00:00:00Z",
        }}
        onProcessed={vi.fn()}
      />,
    );
    expect(screen.getByRole("button", { name: /Pagar/ })).toBeDisabled();
  });
  it("reconciles an already approved payment on 409 without charging again", async () => {
    mockedApi
      .mockRejectedValueOnce(new ApiError(409, "Pago existente"))
      .mockResolvedValueOnce({ data: [approved.data] });
    const processed = vi.fn();
    render(<PaymentForm booking={booking} onProcessed={processed} />);
    fireEvent.click(screen.getByRole("button", { name: /Pagar/ }));
    await screen.findByText("Pago aprobado");
    expect(mockedApi.mock.calls[1][0]).toBe(`/bookings/${booking.id}/payments`);
    expect(processed).toHaveBeenCalledTimes(1);
    expect(
      mockedApi.mock.calls.filter(([, options]) => options?.method === "POST"),
    ).toHaveLength(1);
  });
  it("treats REJECTED as a final payment result", async () => {
    mockedApi.mockResolvedValue({
      data: { ...approved.data, status: "REJECTED" },
    });
    render(<PaymentForm booking={booking} onProcessed={vi.fn()} />);
    fireEvent.click(screen.getByRole("button", { name: /Pagar/ }));
    await screen.findByText("Pago rechazado");
    expect(
      screen.queryByRole("button", { name: /Pagar/ }),
    ).not.toBeInTheDocument();
  });
});
