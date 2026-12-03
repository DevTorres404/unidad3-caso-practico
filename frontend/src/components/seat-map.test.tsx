import { render, screen, fireEvent } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { SeatMap } from "./seat-map";
import { seats } from "@/test/fixtures";
describe("Accessible seat map", () => {
  it("exposes selection without relying on color and blocks sold seats", () => {
    const toggle = vi.fn();
    render(<SeatMap seats={seats} selected={["seat-1"]} onToggle={toggle} />);
    expect(
      screen.getByRole("button", { name: /fila A, asiento 1: seleccionado/ }),
    ).toHaveAttribute("aria-pressed", "true");
    expect(
      screen.getByRole("button", { name: /asiento 3: vendido/ }),
    ).toBeDisabled();
    fireEvent.click(
      screen.getByRole("button", { name: /asiento 2: disponible/ }),
    );
    expect(toggle).toHaveBeenCalledWith(seats[1]);
    fireEvent.click(screen.getByRole("button", { name: /asiento 3: vendido/ }));
    expect(toggle).toHaveBeenCalledTimes(1);
  });
  it("orders rows and seats and disables cancelled inventory", () => {
    render(
      <SeatMap
        seats={[
          {
            ...seats[0],
            id: "b",
            row_label: "B",
            seat_number: 2,
            event_cancelled: true,
          },
          { ...seats[0], id: "a", row_label: "A", seat_number: 1 },
        ]}
        selected={[]}
        onToggle={vi.fn()}
      />,
    );
    const buttons = screen.getAllByRole("button");
    expect(buttons[0]).toHaveAccessibleName(/fila A/);
    expect(buttons[1]).toBeDisabled();
  });
});
